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
    public const STATUS_EXPIRED = 'het_han';

    // số ngày giữ sách cho độc giả kể từ lúc đến lượt
    public const HOLD_DAYS = 3;

    protected $fillable = ['user_id', 'book_id', 'status', 'expires_at'];

    protected $casts = ['expires_at' => 'datetime'];

    /**
     * Cập nhật hạn giữ sách của hàng chờ: huỷ lượt quá hạn, rồi bắt đầu tính hạn cho những người
     * vừa đến lượt (vị trí không vượt quá số bản còn trong kho). Gọi trước khi đọc hàng chờ và sau
     * khi số bản còn lại thay đổi; lệnh reservations:sync chạy định kỳ để bổ sung.
     */
    public static function syncQueue(?int $bookId = null): void
    {
        $bookIds = static::where('status', self::STATUS_WAITING)
            ->when($bookId, fn ($q) => $q->where('book_id', $bookId))
            ->distinct()
            ->pluck('book_id');

        foreach (Book::whereIn('id', $bookIds)->get() as $book) {
            $waiting = static::where('book_id', $book->id)->where('status', self::STATUS_WAITING);

            // sách ngừng cung cấp hoặc hư hỏng thì không ai mượn được: tạm dừng tính hạn, không ai mất lượt
            if ($book->status !== Book::STATUS_AVAILABLE) {
                $waiting->whereNotNull('expires_at')->update(['expires_at' => null]);

                continue;
            }

            // người đã gửi yêu cầu mượn đang chờ duyệt thì không tính là bỏ lượt
            $requested = BorrowRecord::where('book_id', $book->id)
                ->where('status', BorrowRecord::STATUS_PENDING)
                ->pluck('user_id');

            // chỉ người đang thực sự được giữ sách (trong số bản còn lại) mới có thể hết hạn
            $expired = (clone $waiting)->orderBy('id')->take($book->available_quantity)->get()
                ->filter(fn ($r) => $r->expires_at?->isPast() && ! $requested->contains($r->user_id));

            static::whereKey($expired->modelKeys())->where('status', self::STATUS_WAITING)
                ->update(['status' => self::STATUS_EXPIRED]);

            foreach ($waiting->orderBy('id')->get() as $index => $reservation) {
                if ($index >= $book->available_quantity) {
                    if ($reservation->expires_at) {
                        $reservation->update(['expires_at' => null]);
                    }
                } elseif (! $reservation->expires_at) {
                    $reservation->update(['expires_at' => now()->addDays(self::HOLD_DAYS)]);
                }
            }
        }
    }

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
