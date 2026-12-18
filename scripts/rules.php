<?php

declare(strict_types=1);

namespace P5ych0\GameOctane\Tools;

use Generator;
use PhpParser\Error;
use PhpParser\Node;
use PhpParser\Node\Expr\BinaryOp\Equal;
use PhpParser\Node\Expr\BinaryOp\NotEqual;
use PhpParser\Node\Expr\ConstFetch;
use PhpParser\Node\Expr\FuncCall;
use PhpParser\Node\Expr\Variable;
use PhpParser\Node\FunctionLike;
use PhpParser\Node\Name;
use PhpParser\Node\Param;
use PhpParser\Node\PropertyHook;
use PhpParser\Node\Stmt\ClassLike;
use PhpParser\Node\Stmt\ClassMethod;
use PhpParser\Node\Stmt\Global_;
use PhpParser\Node\Stmt\GroupUse;
use PhpParser\Node\Stmt\Namespace_;
use PhpParser\Node\Stmt\Property;
use PhpParser\Node\Stmt\Static_;
use PhpParser\Node\Stmt\Use_;
use PhpParser\ParserFactory;
use RecursiveCallbackFilterIterator;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;

require dirname(__DIR__) . '/vendor/autoload.php';

const SOURCE_LIMIT = 300;
const METHOD_LIMIT = 40;

function walk(Node $node, ?Node $parent = null): Generator
{
    yield [$node, $parent];
    if ($node instanceof Use_ || $node instanceof GroupUse || $node instanceof Namespace_) {
        return;
    }

    foreach ($node->getSubNodeNames() as $key) {
        $value = $node->$key;
        foreach (is_array($value) ? $value : [$value] as $child) {
            if ($child instanceof Node) {
                yield from walk($child, $node);
            }
        }
    }
}

function importKey(int $kind, string $name): string
{
    return $kind . ':' . ($kind === Use_::TYPE_CONSTANT ? $name : strtolower($name));
}

function declaredClasses(array $statements, string $namespace = ''): array
{
    $classes = [];
    foreach ($statements as $statement) {
        foreach (walk($statement) as [$node]) {
            if ($node instanceof Namespace_) {
                $classes += declaredClasses($node->stmts ?? [], $node->name?->toString() ?? '');
            } elseif ($node instanceof ClassLike && $node->name !== null) {
                $classes[strtolower(ltrim($namespace . '\\' . $node->name->toString(), '\\'))] = true;
            }
        }
    }

    return $classes;
}

function registerImports(Use_|GroupUse $node, array &$imports): void
{
    foreach ($node->uses as $item) {
        $kind = $item->type === Use_::TYPE_UNKNOWN ? $node->type : $item->type;
        $imports[importKey($kind, $item->getAlias()->toString())] = $item;
    }
}

function registerName(Name $node, ?Node $parent, string $namespace, array $classes, array &$used, array &$references): void
{
    $kind = match (true) {
        $node->isQualified() => Use_::TYPE_NORMAL,
        $parent instanceof FuncCall => Use_::TYPE_FUNCTION,
        $parent instanceof ConstFetch => Use_::TYPE_CONSTANT,
        default => Use_::TYPE_NORMAL,
    };
    $key = importKey($kind, $node->getFirst());
    $used[$key] = true;
    $localName = strtolower(ltrim($namespace . '\\' . $node->toString(), '\\'));
    if (
        $kind === Use_::TYPE_NORMAL
        && !in_array(strtolower($node->toString()), ['self', 'static', 'parent'], true)
        && !isset($classes[$localName])
    ) {
        $references[$key] = $node;
    }
}

function checkNode(Node $node, callable $report): void
{
    $line = $node->getStartLine();
    if ($node instanceof Name && ($node->isFullyQualified() || $node->isRelative())) {
        $report($line, 'Import ' . $node->toCodeString() . ' instead of using it inline');
    } elseif (($node instanceof Param || $node instanceof Property) && $node->type === null) {
        $report($line, 'Missing parameter or property type');
    } elseif ($node instanceof FunctionLike && !$node instanceof PropertyHook) {
        $magic = $node instanceof ClassMethod
            && in_array($node->name->toLowerString(), ['__construct', '__destruct'], true);
        if ($node->getReturnType() === null && !$magic) {
            $report($line, 'Missing return type');
        }
        if ($node->getEndLine() - $line + 1 > METHOD_LIMIT) {
            $report($line, 'Function or method exceeds ' . METHOD_LIMIT . ' lines');
        }
    }
    if (($node instanceof Property && $node->isStatic()) || $node instanceof Static_
        || $node instanceof Global_ || ($node instanceof Variable && $node->name === 'GLOBALS')
    ) {
        $report($line, 'Do not retain mutable process-wide state');
    } elseif ($node instanceof Equal || $node instanceof NotEqual) {
        $report($line, 'Use strict comparison');
    }
}

function documentedNames(Node $node): array
{
    $used = [];
    $doc = $node->getDocComment();
    if ($doc !== null) {
        preg_match_all('/(?<![$@])\b[A-Za-z_][A-Za-z0-9_]*\b/', $doc->getText(), $names);
        foreach ($names[0] as $name) {
            $used[importKey(Use_::TYPE_NORMAL, $name)] = true;
        }
    }

    return $used;
}

function checkScope(array $statements, callable $report, array $classes, string $namespace = ''): void
{
    $imports = $used = $references = [];
    foreach ($statements as $statement) {
        foreach (walk($statement) as [$node, $parent]) {
            checkNode($node, $report);
            if ($node instanceof Namespace_) {
                checkScope($node->stmts ?? [], $report, $classes, $node->name?->toString() ?? '');
            } elseif ($node instanceof Use_ || $node instanceof GroupUse) {
                registerImports($node, $imports);
            } elseif ($node instanceof Name && !$node->isFullyQualified() && !$node->isRelative()) {
                registerName($node, $parent, $namespace, $classes, $used, $references);
            }
            $used += documentedNames($node);
        }
    }
    foreach (array_diff_key($references, $imports) as $name) {
        $report($name->getStartLine(), 'Missing import for ' . $name->toString());
    }
    foreach (array_diff_key($imports, $used) as $item) {
        $report($item->getStartLine(), 'Unused import ' . $item->getAlias()->toString());
    }
}

$parser = (new ParserFactory())->createForHostVersion();
$errors = 0;
$count = 0;
$sources = $classes = [];
foreach (['src', 'tests', 'scripts', 'bootstrap', 'config', 'routes', 'public'] as $directory) {
    $files = new RecursiveCallbackFilterIterator(
        new RecursiveDirectoryIterator(dirname(__DIR__) . '/' . $directory),
        static fn (SplFileInfo $file): bool => $file->getFilename() !== 'vendor'
            && $file->getPathname() !== dirname(__DIR__) . '/bootstrap/cache',
    );
    foreach (new RecursiveIteratorIterator($files) as $file) {
        if (!$file->isFile() || $file->getExtension() !== 'php') {
            continue;
        }
        ++$count;
        $path = $file->getPathname();
        $report = static function (int $line, string $message) use ($path, &$errors): void {
            ++$errors;
            fprintf(STDERR, "%s:%d %s\n", $path, $line, $message);
        };
        $code = file_get_contents($path);
        if ($code === false) {
            $report(1, 'Cannot read source');
            continue;
        }
        if (!str_starts_with($code, "<?php\n\ndeclare(strict_types=1);\n\n")) {
            $report(1, 'Use the PSR-12 header with strict_types=1');
        }
        $lines = substr_count($code, "\n") + (int) !str_ends_with($code, "\n");
        if ($lines > SOURCE_LIMIT) {
            $report($lines, 'Source exceeds ' . SOURCE_LIMIT . ' lines');
        }
        try {
            $statements = $parser->parse($code) ?? [];
            $classes += declaredClasses($statements);
            $sources[] = [$statements, $report];
        } catch (Error $error) {
            $report($error->getStartLine(), $error->getRawMessage());
        }
    }
}
foreach ($sources as [$statements, $report]) {
    checkScope($statements, $report, $classes);
}
printf("Checked %d PHP files, %d violations.\n", $count, $errors);
exit($errors === 0 ? 0 : 1);
