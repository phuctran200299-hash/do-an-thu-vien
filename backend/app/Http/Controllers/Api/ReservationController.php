<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Book;
use App\Models\BorrowRecord;
use App\Models\Payment;
use App\Models\Reservation;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;

class ReservationController extends Controller
{
    /**
     * Độc giả đặt trước một cuốn sách hiện đã hết (available_quantity = 0).
     */
    public function store(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'book_id' => ['required', 'exists:books,id'],
        ]);

        if ($validator->fails()) {
            return response()->json(['message' => 'Dữ liệu không hợp lệ.', 'errors' => $validator->errors()], 422);
        }

        $user = $request->user();
        Reservation::syncQueue((int) $request->book_id);
        $book = Book::findOrFail($request->book_id);

        if ($book->status !== Book::STATUS_AVAILABLE) {
            return response()->json(['message' => 'Sách đang ngừng cung cấp, không thể đặt trước.'], 422);
        }

        $holding = BorrowRecord::where('user_id', $user->id)
            ->where('book_id', $book->id)
            ->whereIn('status', [BorrowRecord::STATUS_PENDING, BorrowRecord::STATUS_BORROWED, BorrowRecord::STATUS_OVERDUE])
            ->exists();

        if ($holding) {
            return response()->json(['message' => 'Bạn đang mượn hoặc đã gửi yêu cầu mượn cuốn sách này.'], 422);
        }

        if ($book->effectiveAvailableQuantity() > 0) {
            return response()->json(['message' => 'Sách hiện vẫn còn, bạn có thể đăng ký mượn ngay mà không cần đặt trước.'], 422);
        }

        $existing = Reservation::where('user_id', $user->id)
            ->where('book_id', $book->id)
            ->where('status', Reservation::STATUS_WAITING)
            ->exists();

        if ($existing) {
            return response()->json(['message' => 'Bạn đã đặt trước cuốn sách này rồi.'], 422);
        }

        $reservation = Reservation::create([
            'user_id' => $user->id,
            'book_id' => $book->id,
            'status' => Reservation::STATUS_WAITING,
        ]);

        Reservation::syncQueue($book->id);
        $queuePosition = $reservation->queuePosition();

        return response()->json([
            'message' => "Đặt trước thành công. Bạn đang xếp hàng ở vị trí thứ {$queuePosition}.",
            'reservation' => $reservation->load('book'),
        ], 201);
    }

    /**
     * Độc giả xem danh sách sách đã đặt trước của mình.
     */
    public function myReservations(Request $request)
    {
        Reservation::syncQueue();

        $reservations = Reservation::where('user_id', $request->user()->id)
            ->with('book')
            ->orderByDesc('id')
            ->get();

        // lượt đang chờ: kèm vị trí trong hàng và cho biết đã đến lượt mượn chưa
        $reservations->each(function (Reservation $r) {
            if ($r->status === Reservation::STATUS_WAITING) {
                $r->setAttribute('position', $r->queuePosition());
                $r->setAttribute('can_borrow', $r->book->status === Book::STATUS_AVAILABLE && $r->position <= $r->book->available_quantity);
            }
        });

        return response()->json(['reservations' => $reservations]);
    }

    /**
     * Độc giả huỷ đặt trước.
     */
    public function cancel(Request $request, Reservation $reservation)
    {
        if ($reservation->user_id !== $request->user()->id) {
            return response()->json(['message' => 'Bạn không có quyền huỷ đặt trước này.'], 403);
        }

        if ($reservation->status !== Reservation::STATUS_WAITING) {
            return response()->json(['message' => 'Chỉ có thể huỷ lượt đặt trước đang chờ.'], 422);
        }

        // chỉ huỷ khi vẫn đang chờ: nhân viên có thể vừa cho mượn đúng lượt này
        // huỷ xong, những người phía sau tự được dồn lên vì vị trí được tính từ hàng chờ hiện tại
        $cancelled = Reservation::whereKey($reservation->id)
            ->where('status', Reservation::STATUS_WAITING)
            ->update(['status' => Reservation::STATUS_CANCELLED]);

        if (! $cancelled) {
            return response()->json(['message' => 'Chỉ có thể huỷ lượt đặt trước đang chờ.'], 422);
        }
        Reservation::syncQueue($reservation->book_id);

        return response()->json(['message' => 'Đã huỷ đặt trước.']);
    }

    /**
     * Nhân viên/Admin xem danh sách đặt trước theo sách để biết ai đang chờ.
     */
    public function index(Request $request)
    {
        Reservation::syncQueue();

        $query = Reservation::with(['user', 'book']);

        if ($request->filled('book_id')) {
            $query->where('book_id', $request->integer('book_id'));
        }

        if ($request->filled('status')) {
            $query->where('status', $request->string('status'));
        }

        $page = $query->orderBy('id')->paginate(15);

        $page->getCollection()->each(function (Reservation $r) {
            if ($r->status === Reservation::STATUS_WAITING) {
                $r->setAttribute('position', $r->queuePosition());
            }
        });

        // gửi kèm số lượt theo từng trạng thái cho các tab, đỡ phải gọi thêm nhiều request
        $counts = Reservation::selectRaw('status, COUNT(*) as total')->groupBy('status')->pluck('total', 'status');

        return response()->json($page->toArray() + ['counts' => $counts]);
    }

    /**
     * Nhân viên/Admin gỡ một lượt khỏi hàng chờ, người phía sau tự được dồn lên.
     */
    public function remove(Reservation $reservation)
    {
        $removed = Reservation::whereKey($reservation->id)
            ->where('status', Reservation::STATUS_WAITING)
            ->update(['status' => Reservation::STATUS_CANCELLED]);

        if (! $removed) {
            return response()->json(['message' => 'Lượt đặt trước này không còn đang chờ.'], 422);
        }

        Reservation::syncQueue($reservation->book_id);

        return response()->json(['message' => 'Đã huỷ lượt đặt trước.']);
    }

    /**
     * Nhân viên/Admin cho một người trong hàng chờ mượn ngay tại quầy, không cần đúng thứ tự.
     * Phí mượn (nếu có) được ghi nhận là đã thu tại quầy.
     */
    public function lend(Request $request, Reservation $reservation)
    {
        BorrowRecord::syncOverdueStatuses();

        $error = DB::transaction(function () use ($request, $reservation) {
            // khoá sách rồi mới đọc lại lượt đặt, tránh hai người cùng cho mượn một lúc
            $book = Book::whereKey($reservation->book_id)->lockForUpdate()->first();

            if ($reservation->refresh()->status !== Reservation::STATUS_WAITING) {
                return 'Lượt đặt trước này không còn đang chờ.';
            }

            $records = BorrowRecord::where('user_id', $reservation->user_id);

            if (! $reservation->user->is_active) {
                return 'Tài khoản độc giả đang bị khoá.';
            }
            if ($book->status !== Book::STATUS_AVAILABLE || $book->available_quantity < 1) {
                return 'Sách không còn bản nào trong kho để cho mượn.';
            }
            if ((clone $records)->where('status', BorrowRecord::STATUS_OVERDUE)->exists()) {
                return 'Độc giả đang có sách quá hạn chưa trả.';
            }
            if ((clone $records)->where('book_id', $book->id)->whereIn('status', [BorrowRecord::STATUS_PENDING, BorrowRecord::STATUS_BORROWED])->exists()) {
                return 'Độc giả đã có phiếu mượn cuốn này, vui lòng xử lý ở trang Mượn - trả.';
            }
            if ((clone $records)->whereIn('status', [BorrowRecord::STATUS_PENDING, BorrowRecord::STATUS_BORROWED])->count() >= BorrowController::MAX_ACTIVE_BORROWS) {
                return 'Độc giả đã đạt giới hạn số sách mượn cùng lúc.';
            }

            $record = BorrowRecord::create([
                'user_id' => $reservation->user_id,
                'book_id' => $book->id,
                'confirmed_by' => $request->user()->id,
                'borrow_date' => now()->toDateString(),
                'due_date' => now()->addDays(BorrowRecord::DEFAULT_BORROW_DAYS)->toDateString(),
                'status' => BorrowRecord::STATUS_BORROWED,
            ]);

            if ($book->borrow_fee > 0) {
                Payment::create([
                    'borrow_record_id' => $record->id,
                    'user_id' => $reservation->user_id,
                    'amount' => $book->borrow_fee,
                    'payment_status' => Payment::STATUS_PAID,
                    'paid_at' => now(),
                ]);
            }

            $book->decrement('available_quantity');
            $reservation->update(['status' => Reservation::STATUS_DONE]);

            return null;
        });

        if ($error) {
            return response()->json(['message' => $error], 422);
        }

        Reservation::syncQueue($reservation->book_id);

        return response()->json(['message' => 'Đã lập phiếu mượn cho độc giả.']);
    }
}
