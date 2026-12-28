<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Book extends Model
{
    use HasFactory;

    public const STATUS_AVAILABLE = 'available';
    public const STATUS_UNAVAILABLE = 'unavailable';
    public const STATUS_DAMAGED = 'damaged';

    protected $fillable = [
        'category_id',
        'title',
        'cover_image',
        'description',
        'quantity',
        'available_quantity',
        'borrow_fee',
        'status',
        'avg_rating',
        'is_featured',
    ];

    protected $casts = [
        'borrow_fee' => 'decimal:2',
        'avg_rating' => 'decimal:2',
        'is_featured' => 'boolean',
    ];

    // mọi nơi trả sách ra giao diện đều kèm số bản mượn được, để thẻ sách và trang chi tiết hiển thị giống nhau
    protected $withCount = ['waitingReservations'];

    protected $appends = ['borrowable_quantity'];

    public function waitingReservations(): HasMany
    {
        return $this->hasMany(Reservation::class)->where('status', Reservation::STATUS_WAITING);
    }

    /**
     * Số bản người chưa đặt trước mượn được ngay (đã trừ suất của hàng chờ), dùng để hiển thị.
     */
    protected function borrowableQuantity(): Attribute
    {
        // truy vấn chỉ lấy vài cột (vd. book:id,title) thì không đủ dữ liệu để tính, trả về null thay vì báo hết sách
        return Attribute::get(fn () => isset($this->attributes['available_quantity'], $this->attributes['waiting_reservations_count'])
            ? max(0, $this->available_quantity - $this->waiting_reservations_count)
            : null);
    }

    /**
     * Ảnh bìa lưu dạng đường dẫn tương đối (vd: covers/mat-biec.jpg) trong thư mục public,
     * trả về URL đầy đủ để giao diện dùng trực tiếp; URL tuyệt đối do Admin nhập thì giữ nguyên.
     */
    protected function coverImage(): Attribute
    {
        return Attribute::make(
            get: fn (?string $value) => $value && ! preg_match('#^https?://#i', $value) ? url($value) : $value,
            // ảnh nằm trên chính máy chủ này thì chỉ lưu đường dẫn tương đối, tránh phụ thuộc tên miền
            set: fn (?string $value) => $value ? preg_replace('#^'.preg_quote(url('/'), '#').'/#', '', $value) : null,
        );
    }

    public function category(): BelongsTo
    {
        return $this->belongsTo(Category::class);
    }

    public function authors(): BelongsToMany
    {
        return $this->belongsToMany(Author::class, 'book_author');
    }

    public function borrowRecords(): HasMany
    {
        return $this->hasMany(BorrowRecord::class);
    }

    public function favorites(): HasMany
    {
        return $this->hasMany(Favorite::class);
    }

    public function reviews(): HasMany
    {
        return $this->hasMany(Review::class);
    }

    public function reservations(): HasMany
    {
        return $this->hasMany(Reservation::class);
    }

    public function refreshAvgRating(): void
    {
        $this->avg_rating = $this->reviews()->avg('rating') ?? 0;
        $this->save();
    }

    /**
     * Số độc giả đang xếp hàng đặt trước cuốn sách này.
     */
    public function waitingReservationsCount(): int
    {
        return $this->reservations()->where('status', Reservation::STATUS_WAITING)->count();
    }

    /**
     * Độc giả này có được mượn cuốn sách ngay bây giờ không (xét số bản còn lại và thứ tự hàng chờ)?
     * Trả về null nếu được, ngược lại trả về lý do để hiển thị.
     * - Đang xếp hàng: được mượn khi vị trí của mình không vượt quá số bản còn lại.
     * - Chưa đặt trước: chỉ được mượn phần còn lại sau khi trừ suất của những người đang xếp hàng.
     */
    public function borrowBlockReason(int $userId): ?string
    {
        if ($this->available_quantity < 1) {
            return 'Sách hiện đã hết, vui lòng chọn sách khác hoặc đặt trước.';
        }

        $mine = $this->reservations()
            ->where('user_id', $userId)
            ->where('status', Reservation::STATUS_WAITING)
            ->first();

        if ($mine) {
            return $mine->queuePosition() > $this->available_quantity
                ? 'Chưa đến lượt bạn. Vui lòng chờ những độc giả đặt trước bạn.'
                : null;
        }

        return $this->effectiveAvailableQuantity() < 1
            ? 'Sách hiện đang dành cho độc giả đã đặt trước. Vui lòng đặt trước để xếp hàng.'
            : null;
    }

    /**
     * Số bản còn lại dành cho độc giả chưa đặt trước, sau khi trừ phần ưu tiên cho hàng chờ
     * (mỗi người đang chờ giữ một suất). Nhỏ hơn 1 nghĩa là người chưa đặt trước phải xếp hàng.
     */
    public function effectiveAvailableQuantity(): int
    {
        return $this->available_quantity - $this->waitingReservationsCount();
    }
}
