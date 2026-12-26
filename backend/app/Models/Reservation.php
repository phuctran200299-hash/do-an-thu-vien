<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Reservation extends Model
{
    use HasFactory;

    public const STATUS_WAITING = 'cho_sach';
    public const STATUS_DONE = 'hoan_tat';
    public const STATUS_CANCELLED = 'da_huy';

    protected $fillable = ['user_id', 'book_id', 'status'];

    /**
     * Vị trí trong hàng chờ của sách (1 = đứng đầu). Chỉ có nghĩa với lượt đang chờ.
     */
    public function queuePosition(): int
    {
        return static::where('book_id', $this->book_id)
            ->where('status', self::STATUS_WAITING)
            ->where('id', '<=', $this->id)
            ->count();
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function book(): BelongsTo
    {
        return $this->belongsTo(Book::class);
    }
}
