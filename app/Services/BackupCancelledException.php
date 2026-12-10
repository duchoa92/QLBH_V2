<?php

namespace App\Services;

use RuntimeException;

/** Người dùng bấm Hủy trong lúc sao lưu đang chạy. */
class BackupCancelledException extends RuntimeException
{
    public function __construct(string $message = 'Đã hủy sao lưu.')
    {
        parent::__construct($message);
    }
}
