<?php

namespace App\Services\DataPurge;

use RuntimeException;

/** Bản ghi còn bị chứng từ khác tham chiếu: kèm danh sách cần xóa trước. */
class PurgeBlockedException extends RuntimeException
{
    /** @param array<int, array<string, mixed>> $blockers */
    public function __construct(public readonly array $blockers, string $message)
    {
        parent::__construct($message);
    }
}
