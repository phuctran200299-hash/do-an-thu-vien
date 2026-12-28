<?php

namespace App\Console\Commands;

use App\Models\Reservation;
use Illuminate\Console\Command;

class SyncReservations extends Command
{
    protected $signature = 'reservations:sync';

    protected $description = 'Huỷ lượt đặt trước quá hạn giữ sách và chuyển lượt cho người tiếp theo';

    public function handle(): int
    {
        Reservation::syncQueue();
        $this->info('Đã cập nhật hàng chờ đặt trước.');

        return self::SUCCESS;
    }
}
