<?php

declare(strict_types=1);

namespace App\Http\Templates\Inertia;

/** A message of the server for the page that renders it; plain text. */
final readonly class NoticeProps
{
    /** @param 'info'|'success'|'warning'|'danger' $type */
    public function __construct(
        public string $type,
        public string $content,
        public string $title = '',
    ) {
    }
}
