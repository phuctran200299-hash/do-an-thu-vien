<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * Bỏ trạng thái "san_sang" của đặt trước: những lượt đang ở trạng thái này quay lại hàng chờ
     * (cho_sach). Quyền mượn trước được tính từ vị trí trong hàng chờ nên không cần lưu trạng thái riêng.
     */
    public function up(): void
    {
        DB::table('reservations')->where('status', 'san_sang')->update(['status' => 'cho_sach']);
    }

    public function down(): void
    {
        // không khôi phục được: không biết lượt nào từng ở trạng thái "san_sang"
    }
};
