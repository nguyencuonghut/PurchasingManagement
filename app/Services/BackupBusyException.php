<?php

namespace App\Services;

use RuntimeException;

/** Có một backup thủ công khác đang chạy (khóa chống bấm trùng chưa được nhả). */
class BackupBusyException extends RuntimeException
{
}
