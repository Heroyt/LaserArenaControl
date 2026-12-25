<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Http\Inertia\SharedProps;
use Lsr\Dto\Notice;
use Lsr\Enums\NoticeType;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * A Vue page gets everything the Latte layout shows: errors, the notices of the request and the session's flash messages.
 */
final class VuePageNoticesTest extends TestCase
{
    #[Test]
    public function errors_notices_and_flash_messages_become_one_list_with_their_types(): void {
        $notices = SharedProps::notices(
            ['Saving failed'],
            ['Saved', ['type' => 'success', 'title' => 'Done', 'content' => 'Imported'], ['type' => 'odd', 'content' => 'Note']],
            [new Notice('Broken vest', NoticeType::ERROR), new Notice('Check the printer', NoticeType::WARNING)],
        );

        self::assertSame(
            [
                ['danger', 'Saving failed', ''],
                ['info', 'Saved', ''],
                ['success', 'Imported', 'Done'],
                ['info', 'Note', ''],
                ['danger', 'Broken vest', ''],
                ['warning', 'Check the printer', ''],
            ],
            array_map(static fn ($n): array => [$n->type, $n->content, $n->title], $notices),
        );
    }
}
