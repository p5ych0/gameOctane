<?php

declare(strict_types=1);

namespace P5ych0\GameOctane\Tools;

use RuntimeException;

function runRules(string $directory, int $expectedExit, string $expectedMessage): void
{
    $process = proc_open(
        [PHP_BINARY, 'scripts/rules.php'],
        [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['redirect', 1]],
        $pipes,
        $directory,
    );
    if (!is_resource($process)) {
        throw new RuntimeException('Cannot start the rules checker.');
    }
    $output = stream_get_contents($pipes[1]);
    fclose($pipes[1]);
    $exit = proc_close($process);
    if (
        $exit !== $expectedExit
        || $output === false
        || !str_contains($output, $expectedMessage)
        || !str_contains($output, $expectedExit . ' violations.')
    ) {
        throw new RuntimeException('Unexpected rules result: ' . $exit . "\n" . $output);
    }
}

$header = "<?php\n\ndeclare(strict_types=1);\n\n";
$valid = $header . <<<'PHP'
namespace Fixture;

use RuntimeException;

final class Valid
{
    public function validate(int $value): void
    {
        if ($value === 0) {
            throw new RuntimeException('Zero');
        }
    }
}
PHP;
$valid .= "\n";
$withoutImport = str_replace("use RuntimeException;\n", '', $valid);
$padded = $valid . str_repeat("// Padding for the file-size boundary.\n", 300 - substr_count($valid, "\n"));
$method = $header . "namespace Fixture;\nfunction boundary(): void\n{\n"
    . str_repeat("    // Method-size boundary.\n", 37) . "}\n";
$fixtures = [
    'static property' => [str_replace('    public function', '    private static int $cache = 0;' . "\n    public function", $valid), 'Do not retain mutable process-wide state'],
    'static local' => [str_replace("throw new RuntimeException('Zero');", "static \$cache = 0; throw new RuntimeException('Zero');", $valid), 'Do not retain mutable process-wide state'],
    'global alias' => [str_replace("throw new RuntimeException('Zero');", "global \$cache; throw new RuntimeException('Zero');", $valid), 'Do not retain mutable process-wide state'],
    'GLOBALS access' => [str_replace("throw new RuntimeException('Zero');", "\$GLOBALS['cache'] = 0; throw new RuntimeException('Zero');", $valid), 'Do not retain mutable process-wide state'],
    '41-line method' => [str_replace("}\n", "    // One line too many.\n}\n", $method), 'Function or method exceeds 40 lines'],
    'inline FQN' => [
        str_replace('new RuntimeException', 'new \\RuntimeException', $withoutImport),
        'instead of using it inline',
    ],
    'missing parameter type' => [str_replace('int $value', '$value', $valid), 'Missing parameter or property type'],
    'missing property type' => [str_replace('    public function', '    private $value;' . "\n    public function", $valid),
        'Missing parameter or property type'],
    'missing return type' => [str_replace(': void', '', $valid), 'Missing return type'],
    'loose comparison' => [str_replace('===', '==', $valid), 'Use strict comparison'],
    'loose inequality' => [str_replace('===', '!=', $valid), 'Use strict comparison'],
    '301 lines without trailing newline' => [$padded . '// One line too many.', 'Source exceeds 300 lines'],
    'missing built-in import' => [$withoutImport, 'Missing import for RuntimeException'],
    'missing qualified import' => [str_replace('new RuntimeException', 'new Other\\Error', $withoutImport),
        'Missing import for Other\\Error'],
    'missing return import' => [str_replace(': void', ': DateTimeImmutable', $valid),
        'Missing import for DateTimeImmutable'],
    'missing attribute import' => [str_replace('final class', '#[Attribute]' . "\nfinal class", $valid),
        'Missing import for Attribute'],
    'nested closure missing import' => [str_replace("throw new RuntimeException('Zero');", <<<'PHP'
            $callback = static function (): void { throw new LogicException('Nested'); };
            $callback();
PHP, $withoutImport), 'Missing import for LogicException'],
    'unused import' => [str_replace('use RuntimeException;', 'use RuntimeException;' . "\nuse LogicException;", $valid),
        'Unused import LogicException'],
    'invalid header' => [str_replace("<?php\n\n", "<?php\n", $valid), 'Use the PSR-12 header'],
];
$directory = sys_get_temp_dir() . '/cardgames-rules-' . bin2hex(random_bytes(8));
mkdir($directory);
foreach (['src', 'tests', 'scripts', 'bootstrap', 'config', 'routes', 'public'] as $folder) {
    mkdir($directory . '/' . $folder);
}
// Each mutation is parsed in a disposable tree; the actual project stays untouched.
copy(__DIR__ . '/rules.php', $directory . '/scripts/rules.php');
symlink(dirname(__DIR__) . '/vendor', $directory . '/vendor');
$fixture = $directory . '/src/Fixture.php';
try {
    file_put_contents($fixture, $method);
    runRules($directory, 0, '0 violations.');
    file_put_contents($fixture, $padded);
    runRules($directory, 0, '0 violations.');
    foreach ($fixtures as $label => [$code, $message]) {
        file_put_contents($fixture, $code);
        runRules($directory, 1, $message);
        printf("Rejected rules fixture: %s\n", $label);
    }
    unlink($fixture);
    $fixture = $directory . '/tests/Fixture.php';
    file_put_contents($fixture, $padded . '// One line too many.');
    runRules($directory, 1, 'Source exceeds 300 lines');
    file_put_contents($fixture, $header . <<<'PHP'
namespace Fixture;

use DateTimeImmutable as Time;
use PhpParser\Node\{Expr, Name};

class ParentType {}
class ChildType extends ParentType
{
    public function value(self $own, parent $parent, Other $other, Time $time, Expr $expr, Name $name): static
    {
        return $this;
    }
}
PHP);
    file_put_contents($directory . '/src/Other.php', $header . "namespace Fixture;\nfinal class Other {}\n");
    runRules($directory, 0, '0 violations.');
    unlink($directory . '/src/Other.php');
    unlink($fixture);
    runRules($directory, 0, '0 violations.');
    printf("Rules self-test passed: %d rejected mutations and clean controls.\n", count($fixtures) + 1);
} finally {
    foreach (['src/Fixture.php', 'tests/Fixture.php', 'src/Other.php', 'scripts/rules.php', 'vendor'] as $path) {
        if (file_exists($directory . '/' . $path) || is_link($directory . '/' . $path)) {
            unlink($directory . '/' . $path);
        }
    }
    foreach (['src', 'tests', 'scripts', 'bootstrap', 'config', 'routes', 'public'] as $folder) {
        rmdir($directory . '/' . $folder);
    }
    rmdir($directory);
}
