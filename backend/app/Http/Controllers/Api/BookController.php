<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Book;
use App\Models\Fine;
use App\Models\Reservation;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;

class BookController extends Controller
{
    /**
     * UC02 - Tìm kiếm / lọc sách (công khai).
     * Tham số hỗ trợ: q (từ khoá), category_id, author_id, status, per_page
     */
    public function index(Request $request)
    {
        Reservation::syncQueue();

        $query = Book::query()->with(['category', 'authors']);

        if ($request->filled('q')) {
            $keyword = $request->string('q');
            $query->where(function ($q) use ($keyword) {
                $q->where('title', 'like', "%{$keyword}%")
                    ->orWhereHas('authors', fn ($a) => $a->where('name', 'like', "%{$keyword}%"));
            });
        }

        if ($request->filled('category_id')) {
            $query->where('category_id', $request->integer('category_id'));
        }

        if ($request->filled('author_id')) {
            $query->whereHas('authors', fn ($a) => $a->where('authors.id', $request->integer('author_id')));
        }

        if ($request->filled('status')) {
            $query->where('status', $request->string('status'));
        }

        $sort = $request->string('sort', 'created_at')->toString();
        $direction = $request->string('direction', 'desc')->toString();
        if (in_array($sort, ['title', 'created_at', 'avg_rating', 'borrow_fee'], true)) {
            $query->orderBy($sort, $direction === 'asc' ? 'asc' : 'desc');
        }

        $perPage = min(max((int) $request->input('per_page', 12), 1), 50);

        return response()->json($query->paginate($perPage));
    }

    /**
     * UC04 - Xem sách nổi bật: sách mới, sách được mượn nhiều, sách đánh giá cao.
     */
    public function featured()
    {
        Reservation::syncQueue();

        $newest = Book::with(['category', 'authors'])->orderByDesc('created_at')->limit(10)->get();

        $mostBorrowed = Book::withCount('borrowRecords')
            ->with(['category', 'authors'])
            ->orderByDesc('borrow_records_count')
            ->limit(10)
            ->get();

        $topRated = Book::with(['category', 'authors'])
            ->orderByDesc('avg_rating')
            ->limit(10)
            ->get();

        // UC32 - sách do Admin chủ động ghim làm nổi bật trên trang chủ
        $adminFeatured = Book::with(['category', 'authors'])
            ->where('is_featured', true)
            ->orderByDesc('updated_at')
            ->limit(10)
            ->get();

        return response()->json([
            'admin_featured' => $adminFeatured,
            'newest' => $newest,
            'most_borrowed' => $mostBorrowed,
            'top_rated' => $topRated,
        ]);
    }

    /**
     * UC03 - Xem chi tiết sách.
     */
    public function show(Book $book)
    {
        Reservation::syncQueue($book->id);
        $book->load(['category', 'authors', 'reviews.user']);

        // Hàng chờ đặt trước được ưu tiên: mỗi người đang chờ giữ một suất, nên số bản
        // người chưa đặt trước mượn được = số còn lại trừ số người đang xếp hàng
        $book->loadCount('waitingReservations'); // đếm lại, hàng chờ vừa được cập nhật ở trên
        $book->setAttribute('reserved_quantity', min($book->waiting_reservations_count, $book->available_quantity));

        // Độc giả đang đăng nhập (route công khai nên lấy qua guard sanctum): cho biết lượt đặt trước của chính họ
        $myReservation = null;
        if ($user = auth('sanctum')->user()) {
            $mine = $book->reservations()->where('user_id', $user->id)
                ->where('status', Reservation::STATUS_WAITING)
                ->first();
            if ($mine) {
                $position = $mine->queuePosition();
                $myReservation = [
                    'id' => $mine->id,
                    'status' => $mine->status,
                    'position' => $position,
                    'expires_at' => $mine->expires_at,
                    'can_borrow' => $book->status === Book::STATUS_AVAILABLE && $position <= $book->available_quantity,
                ];
            }
        }

        return response()->json(['book' => $book, 'my_reservation' => $myReservation]);
    }

    /**
     * Ô tình trạng để trống gửi lên là null, trong khi cột không cho phép null: khi đó giữ nguyên / lấy mặc định.
     */
    private function fillBlankFields(array $data): array
    {
        if (array_key_exists('status', $data) && $data['status'] === null) {
            unset($data['status']);
        }

        return $data;
    }

    /**
     * UC25 - Admin thêm sách mới.
     */
    public function store(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'title' => ['required', 'string', 'max:255'],
            'category_id' => ['nullable', 'exists:categories,id'],
            'cover_image' => ['nullable', 'string', 'max:255'],
            'description' => ['nullable', 'string', 'max:20000'],
            'quantity' => ['required', 'integer', 'min:0', 'max:100000'],
            'borrow_fee' => ['required', 'integer', 'min:0', 'max:10000000', 'multiple_of:1000'],
            'status' => ['nullable', 'in:available,unavailable,damaged'],
            'author_ids' => ['nullable', 'array'],
            'author_ids.*' => ['exists:authors,id'],
        ]);

        if ($validator->fails()) {
            return response()->json(['message' => 'Dữ liệu không hợp lệ.', 'errors' => $validator->errors()], 422);
        }

        $data = $validator->validated();
        $data = $this->fillBlankFields($data);
        $data['available_quantity'] = $data['quantity'];

        $book = DB::transaction(function () use ($data) {
            $book = Book::create($data);
            if (! empty($data['author_ids'])) {
                $book->authors()->sync($data['author_ids']);
            }

            return $book;
        });

        return response()->json(['message' => 'Thêm sách thành công.', 'book' => $book->load(['category', 'authors'])], 201);
    }

    /**
     * UC25 - Admin cập nhật thông tin sách.
     */
    public function update(Request $request, Book $book)
    {
        $validator = Validator::make($request->all(), [
            'title' => ['sometimes', 'required', 'string', 'max:255'],
            'category_id' => ['nullable', 'exists:categories,id'],
            'cover_image' => ['nullable', 'string', 'max:255'],
            'description' => ['nullable', 'string', 'max:20000'],
            'quantity' => ['sometimes', 'required', 'integer', 'min:0', 'max:100000'],
            'borrow_fee' => ['sometimes', 'required', 'integer', 'min:0', 'max:10000000', 'multiple_of:1000'],
            'status' => ['nullable', 'in:available,unavailable,damaged'],
            'author_ids' => ['nullable', 'array'],
            'author_ids.*' => ['exists:authors,id'],
        ]);

        if ($validator->fails()) {
            return response()->json(['message' => 'Dữ liệu không hợp lệ.', 'errors' => $validator->errors()], 422);
        }

        $data = $this->fillBlankFields($validator->validated());

        // không cho giảm tổng số lượng xuống dưới số bản độc giả đang giữ, nếu không khi trả lại sẽ vượt tổng
        $onLoan = $book->quantity - $book->available_quantity;
        if (isset($data['quantity']) && $data['quantity'] < $onLoan) {
            return response()->json(['message' => "Không thể giảm số lượng xuống dưới {$onLoan} bản đang được mượn."], 422);
        }

        DB::transaction(function () use ($data, $book) {
            // nếu tăng/giảm tổng số lượng, điều chỉnh available_quantity theo cùng độ chênh lệch
            if (array_key_exists('quantity', $data)) {
                $diff = $data['quantity'] - $book->quantity;
                $data['available_quantity'] = max(0, $book->available_quantity + $diff);
            }

            $authorIds = $data['author_ids'] ?? null;
            unset($data['author_ids']);

            $book->update($data);

            if ($authorIds !== null) {
                $book->authors()->sync($authorIds);
            }
        });

        return response()->json(['message' => 'Cập nhật sách thành công.', 'book' => $book->fresh(['category', 'authors'])]);
    }

    /**
     * UC32 - Admin ghim/bỏ ghim sách làm "sách nổi bật" hiển thị thủ công trên trang chủ.
     */
    public function toggleFeatured(Book $book)
    {
        $book->update(['is_featured' => ! $book->is_featured]);

        return response()->json([
            'message' => $book->is_featured ? 'Đã ghim sách vào mục nổi bật.' : 'Đã bỏ ghim sách khỏi mục nổi bật.',
            'book' => $book,
        ]);
    }

    /**
     * UC20 - Nhân viên cập nhật tình trạng sách (còn/hư hỏng/ngừng cung cấp) - không được sửa các
     * thông tin khác của sách (chỉ Admin mới có toàn quyền CRUD qua update() ở trên).
     */
    public function updateStatus(Request $request, Book $book)
    {
        $validator = Validator::make($request->all(), [
            'status' => ['required', 'in:available,unavailable,damaged'],
        ]);

        if ($validator->fails()) {
            return response()->json(['message' => 'Dữ liệu không hợp lệ.', 'errors' => $validator->errors()], 422);
        }

        $book->update(['status' => $request->status]);

        return response()->json(['message' => 'Cập nhật tình trạng sách thành công.', 'book' => $book->fresh()]);
    }

    /**
     * UC25 - Admin xoá sách (chỉ cho phép khi không còn giao dịch mượn đang xử lý).
     */
    public function destroy(Book $book)
    {
        $hasActiveBorrow = $book->borrowRecords()
            ->whereIn('status', ['cho_xac_nhan', 'dang_muon', 'qua_han'])
            ->exists();

        if ($hasActiveBorrow) {
            return response()->json([
                'message' => 'Không thể xoá sách đang có giao dịch mượn chưa hoàn tất. Hãy chuyển trạng thái sách sang "unavailable" thay vì xoá.',
            ], 422);
        }

        // xoá sách sẽ xoá theo lịch sử mượn, nên phải thu hết phí phạt trước
        $hasUnpaidFine = Fine::where('status', Fine::STATUS_UNPAID)
            ->whereHas('borrowRecord', fn ($q) => $q->where('book_id', $book->id))
            ->exists();

        if ($hasUnpaidFine) {
            return response()->json(['message' => 'Không thể xoá sách còn khoản phí phạt chưa thu.'], 422);
        }

        $book->delete();

        return response()->json(['message' => 'Xoá sách thành công.']);
    }
}
