<?php

declare(strict_types=1);

namespace Tests\Unit;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class HighlightPlayerTest extends TestCase
{
    /**
     * Two players who are each other's favourite, in a highlight stored with legacy player models: each names the other,
     * so their objects form a cycle. Read in a process of its own with little memory and stack, which a reading that
     * follows the cycle would exhaust.
     */
    #[Test]
    public function a_stored_pair_that_names_each_other_is_read_one_level_deep(): void {
        $read = <<<'PHP'
            require $argv[1];
            $first = (object) ['vest' => 1, 'name' => 'Alpha'];
            $second = (object) ['vest' => 2, 'name' => 'Bravo', 'favouriteTarget' => $first, 'favouriteTargetOf' => $first];
            $first->favouriteTarget = $first->favouriteTargetOf = $second;
            echo json_encode(App\DataObjects\Highlights\HighlightPlayer::fromStored($first));
            PHP;
        $process = proc_open(
            [PHP_BINARY, '-d', 'memory_limit=32M', '-d', 'zend.max_allowed_stack_size=1M', '-d', 'display_errors=stderr', '-r', $read, '--', dirname(__DIR__, 2) . '/vendor/autoload.php'],
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
        );
        self::assertNotFalse($process);
        $output = (string) stream_get_contents($pipes[1]);
        $errors = (string) stream_get_contents($pipes[2]);

        self::assertSame(0, proc_close($process), substr($errors, 0, 500));
        $other = ['vest' => 2, 'name' => 'Bravo', 'favouriteTarget' => null, 'favouriteTargetOf' => null];
        self::assertSame(
            ['vest' => 1, 'name' => 'Alpha', 'favouriteTarget' => $other, 'favouriteTargetOf' => $other],
            json_decode($output, true),
        );
    }
}
