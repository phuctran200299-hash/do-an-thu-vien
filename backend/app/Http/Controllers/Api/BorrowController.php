<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Book;
use App\Models\BorrowRecord;
use App\Models\Fine;
use App\Models\Payment;
use App\Models\Reservation;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;

class BorrowController extends Controller
{
    public const MAX_ACTIVE_BORROWS = 5;

    /**
     * UC08 - Độc giả gửi yêu cầu mượn sách.
     * UC09 - Nếu sách có phí, tự tạo một bản ghi thanh toán ở trạng thái "pending" kèm theo.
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
        BorrowRecord::syncOverdueStatuses();

        $hasOverdue = BorrowRecord::where('user_id', $user->id)
            ->where('status', BorrowRecord::STATUS_OVERDUE)
            ->exists();

        if ($hasOverdue) {
            return response()->json(['message' => 'Bạn đang có sách quá hạn chưa trả. Vui lòng trả sách trước khi mượn thêm.'], 422);
        }

        $activeCount = BorrowRecord::where('user_id', $user->id)
            ->whereIn('status', [BorrowRecord::STATUS_PENDING, BorrowRecord::STATUS_BORROWED])
            ->count();

        if ($activeCount >= self::MAX_ACTIVE_BORROWS) {
            return response()->json(['message' => 'Bạn đã đạt giới hạn số sách được mượn/đang chờ xử lý cùng lúc.'], 422);
        }

        Reservation::syncQueue((int) $request->book_id);
        $book = Book::findOrFail($request->book_id);

        if ($book->status !== Book::STATUS_AVAILABLE) {
            return response()->json(['message' => 'Sách hiện đã hết, vui lòng chọn sách khác hoặc đặt trước.'], 400);
        }

        // hết sách, hoặc còn bản nhưng phải nhường cho những độc giả đang xếp hàng đặt trước
        if ($reason = $book->borrowBlockReason($user->id)) {
            return response()->json(['message' => $reason], 400);
        }

        $alreadyRequested = BorrowRecord::where('user_id', $user->id)
            ->where('book_id', $book->id)
            ->whereIn('status', [BorrowRecord::STATUS_PENDING, BorrowRecord::STATUS_BORROWED])
            ->exists();

        if ($alreadyRequested) {
            return response()->json(['message' => 'Bạn đã có một yêu cầu mượn cuốn sách này đang được xử lý.'], 422);
        }

        $record = DB::transaction(function () use ($user, $book) {
            $record = BorrowRecord::create([
                'user_id' => $user->id,
                'book_id' => $book->id,
                'borrow_date' => now()->toDateString(),
                'due_date' => now()->addDays(BorrowRecord::DEFAULT_BORROW_DAYS)->toDateString(),
                'status' => BorrowRecord::STATUS_PENDING,
            ]);

            if ($book->borrow_fee > 0) {
                Payment::create([
                    'borrow_record_id' => $record->id,
                    'user_id' => $user->id,
                    'amount' => $book->borrow_fee,
                    'payment_status' => Payment::STATUS_PENDING,
                ]);
            }

            return $record;
        });

        $needsPayment = $book->borrow_fee > 0;

        return response()->json([
            'message' => $needsPayment
                ? 'Đã tạo yêu cầu mượn. Sách này có phí, vui lòng thanh toán để yêu cầu được xử lý.'
                : 'Gửi yêu cầu mượn sách thành công, vui lòng chờ nhân viên thư viện xác nhận.',
            'borrow_record' => $record->load(['book', 'payments']),
        ], 201);
    }

    /**
     * UC09 - Độc giả thanh toán phí mượn cho yêu cầu đang chờ (giả lập thanh toán nội bộ, không tích hợp cổng thanh toán thật).
     */
    public function pay(Request $request, BorrowRecord $borrowRecord)
    {
        if ($borrowRecord->user_id !== $request->user()->id) {
            return response()->json(['message' => 'Bạn không có quyền thanh toán cho yêu cầu này.'], 403);
        }

        if ($borrowRecord->status !== BorrowRecord::STATUS_PENDING) {
            return response()->json(['message' => 'Yêu cầu mượn này không còn ở trạng thái chờ xác nhận, không thể thanh toán.'], 422);
        }

        $payment = $borrowRecord->payments()->where('payment_status', Payment::STATUS_PENDING)->latest()->first();

        if (! $payment) {
            return response()->json(['message' => 'Không có khoản thanh toán nào đang chờ xử lý.'], 422);
        }

        $payment->update(['payment_status' => Payment::STATUS_PAID, 'paid_at' => now()]);

        return response()->json(['message' => 'Thanh toán thành công. Yêu cầu mượn sách sẽ được nhân viên xác nhận.', 'payment' => $payment]);
    }

    /**
     * UC10/UC11/UC12 - Độc giả xem sách đang mượn và lịch sử mượn - trả của chính mình.
     */
    public function myBorrows(Request $request)
    {
        BorrowRecord::syncOverdueStatuses();

        $query = BorrowRecord::where('user_id', $request->user()->id)->with(['book', 'payments', 'fines']);

        if ($request->filled('status')) {
            $query->where('status', $request->string('status'));
        }

        return response()->json($query->orderByDesc('created_at')->paginate(10));
    }

    /**
     * UC17/UC28 - Nhân viên/Admin xem danh sách yêu cầu mượn theo bộ lọc.
     */
    public function index(Request $request)
    {
        BorrowRecord::syncOverdueStatuses();

        $query = BorrowRecord::with(['user', 'book', 'confirmedBy', 'payments', 'fines']);

        if ($request->filled('status')) {
            $query->where('status', $request->string('status'));
        }

        if ($request->filled('user_id')) {
            $query->where('user_id', $request->integer('user_id'));
        }

        if ($request->filled('book_id')) {
            $query->where('book_id', $request->integer('book_id'));
        }

        $this->applyKeyword($query, $request);

        return response()->json($query->orderByDesc('created_at')->paginate(15));
    }

    /**
     * Đọc phiếu mượn mới nhất và khoá dòng đó đến hết transaction, người đến sau phải đợi.
     */
    private function lockRecord(BorrowRecord $borrowRecord): BorrowRecord
    {
        return BorrowRecord::whereKey($borrowRecord->id)->lockForUpdate()->first();
    }

    /**
     * Lọc theo từ khoá: tên/email độc giả hoặc tên sách.
     */
    private function applyKeyword($query, Request $request): void
    {
        if (! $request->filled('q')) {
            return;
        }

        $keyword = $request->string('q')->toString();
        $query->where(function ($q) use ($keyword) {
            $q->whereHas('user', fn ($u) => $u->where('name', 'like', "%{$keyword}%")->orWhere('email', 'like', "%{$keyword}%"))
                ->orWhereHas('book', fn ($b) => $b->where('title', 'like', "%{$keyword}%"));
        });
    }

    /**
     * Số lượng giao dịch theo từng trạng thái (dùng cho các tab và huy hiệu ở khu vực nghiệp vụ),
     * gộp vào một truy vấn thay vì gọi danh sách nhiều lần.
     */
    public function summary()
    {
        BorrowRecord::syncOverdueStatuses();

        $counts = BorrowRecord::selectRaw('status, COUNT(*) as total')->groupBy('status')->pluck('total', 'status');

        return response()->json(collect([
            BorrowRecord::STATUS_PENDING,
            BorrowRecord::STATUS_BORROWED,
            BorrowRecord::STATUS_OVERDUE,
            BorrowRecord::STATUS_RETURNED,
            BorrowRecord::STATUS_CANCELLED,
        ])->mapWithKeys(fn ($s) => [$s => (int) ($counts[$s] ?? 0)]));
    }

    /**
     * UC19/UC29 - Danh sách giao dịch quá hạn.
     */
    public function overdue(Request $request)
    {
        BorrowRecord::syncOverdueStatuses();

        $query = BorrowRecord::with(['user', 'book', 'payments', 'fines'])
            ->where('status', BorrowRecord::STATUS_OVERDUE);

        $this->applyKeyword($query, $request);

        return response()->json(
            $query->orderBy('due_date')->paginate(15)
        );
    }

    /**
     * UC17 - Nhân viên/Admin xác nhận yêu cầu mượn: trừ số lượng sách, chuyển trạng thái Đang mượn.
     * Nếu sách có phí, yêu cầu phải được thanh toán trước khi xác nhận.
     */
    public function approve(Request $request, BorrowRecord $borrowRecord)
    {
        if ($borrowRecord->status !== BorrowRecord::STATUS_PENDING) {
            return response()->json(['message' => 'Yêu cầu này không ở trạng thái chờ xác nhận.'], 422);
        }

        if ($borrowRecord->book->status !== Book::STATUS_AVAILABLE) {
            return response()->json(['message' => 'Sách đang ngừng cung cấp hoặc hư hỏng, không thể xác nhận cho mượn.'], 422);
        }

        $unpaidExists = $borrowRecord->payments()->where('payment_status', '!=', Payment::STATUS_PAID)->exists();
        if ($unpaidExists) {
            return response()->json(['message' => 'Độc giả chưa thanh toán phí mượn, chưa thể xác nhận.'], 422);
        }

        Reservation::syncQueue($borrowRecord->book_id);

        $result = DB::transaction(function () use ($borrowRecord, $request) {
            $book = Book::where('id', $borrowRecord->book_id)->lockForUpdate()->first();

            // đọc lại sau khi khoá: tránh hai người cùng xác nhận một yêu cầu làm trừ kho hai lần
            if ($borrowRecord->refresh()->status !== BorrowRecord::STATUS_PENDING) {
                return null;
            }

            // xét lại ngay lúc xác nhận: giữa lúc gửi yêu cầu và lúc duyệt, hàng chờ có thể đã thay đổi
            if ($book->borrowBlockReason($borrowRecord->user_id) !== null) {
                return null;
            }

            $book->decrement('available_quantity');

            // độc giả đang xếp hàng chờ cuốn này thì lượt đặt trước hoàn tất khi yêu cầu mượn được xác nhận
            // (nếu yêu cầu bị từ chối hoặc huỷ thì vẫn giữ nguyên chỗ trong hàng chờ)
            Reservation::where('user_id', $borrowRecord->user_id)
                ->where('book_id', $borrowRecord->book_id)
                ->where('status', Reservation::STATUS_WAITING)
                ->update(['status' => Reservation::STATUS_DONE]);

            $borrowRecord->update([
                'status' => BorrowRecord::STATUS_BORROWED,
                'confirmed_by' => $request->user()->id,
                'borrow_date' => now()->toDateString(),
                'due_date' => now()->addDays(BorrowRecord::DEFAULT_BORROW_DAYS)->toDateString(),
            ]);

            return $borrowRecord;
        });

        if (! $result) {
            return response()->json(['message' => 'Không thể xác nhận: yêu cầu đã được xử lý, sách không còn bản, hoặc đang dành cho độc giả đặt trước.'], 422);
        }

        return response()->json(['message' => 'Xác nhận yêu cầu mượn thành công.', 'borrow_record' => $result->load(['user', 'book'])]);
    }

    /**
     * UC17 - Nhân viên/Admin từ chối yêu cầu mượn.
     */
    public function reject(Request $request, BorrowRecord $borrowRecord)
    {
        if ($borrowRecord->status !== BorrowRecord::STATUS_PENDING) {
            return response()->json(['message' => 'Yêu cầu này không ở trạng thái chờ xác nhận.'], 422);
        }

        $done = DB::transaction(function () use ($borrowRecord, $request) {
            // khoá phiếu rồi kiểm tra lại: có thể người khác vừa duyệt/từ chối xong
            if ($this->lockRecord($borrowRecord)->status !== BorrowRecord::STATUS_PENDING) {
                return false;
            }

            $borrowRecord->update([
                'status' => BorrowRecord::STATUS_CANCELLED,
                'confirmed_by' => $request->user()->id,
            ]);

            // đóng mọi khoản thanh toán còn dang dở (đã trả hoặc đang chờ) của yêu cầu bị từ chối,
            // tránh để lại thanh toán "pending" mồ côi có thể bị thanh toán nhầm sau khi đã huỷ
            $borrowRecord->payments()->where('payment_status', '!=', Payment::STATUS_FAILED)
                ->update(['payment_status' => Payment::STATUS_FAILED]);

            return true;
        });

        if (! $done) {
            return response()->json(['message' => 'Phiếu này vừa được người khác xử lý.'], 422);
        }

        return response()->json(['message' => 'Đã từ chối yêu cầu mượn.', 'borrow_record' => $borrowRecord->load(['user', 'book'])]);
    }

    /**
     * Độc giả tự huỷ yêu cầu đang ở trạng thái chờ xác nhận.
     */
    public function cancel(Request $request, BorrowRecord $borrowRecord)
    {
        if ($borrowRecord->user_id !== $request->user()->id) {
            return response()->json(['message' => 'Bạn không có quyền huỷ yêu cầu này.'], 403);
        }

        if ($borrowRecord->status !== BorrowRecord::STATUS_PENDING) {
            return response()->json(['message' => 'Chỉ có thể huỷ yêu cầu đang ở trạng thái chờ xác nhận.'], 422);
        }

        $done = DB::transaction(function () use ($borrowRecord) {
            // khoá phiếu rồi kiểm tra lại: nhân viên có thể vừa duyệt xong
            if ($this->lockRecord($borrowRecord)->status !== BorrowRecord::STATUS_PENDING) {
                return false;
            }

            $borrowRecord->update(['status' => BorrowRecord::STATUS_CANCELLED]);

            // đóng mọi khoản thanh toán còn dang dở, tránh mồ côi thanh toán "pending"/"paid"
            $borrowRecord->payments()->where('payment_status', '!=', Payment::STATUS_FAILED)
                ->update(['payment_status' => Payment::STATUS_FAILED]);

            return true;
        });

        if (! $done) {
            return response()->json(['message' => 'Phiếu này vừa được người khác xử lý.'], 422);
        }

        return response()->json(['message' => 'Đã huỷ yêu cầu mượn sách.']);
    }

    /**
     * (Mở rộng) - Độc giả tự gia hạn thêm hạn trả, giới hạn 1 lần/lượt mượn,
     * chỉ áp dụng khi sách chưa quá hạn và không có ai đang đặt trước sách này.
     */
    public function renew(Request $request, BorrowRecord $borrowRecord)
    {
        if ($borrowRecord->user_id !== $request->user()->id) {
            return response()->json(['message' => 'Bạn không có quyền gia hạn yêu cầu này.'], 403);
        }

        BorrowRecord::syncOverdueStatuses();
        $borrowRecord->refresh();

        if ($borrowRecord->status !== BorrowRecord::STATUS_BORROWED) {
            return response()->json(['message' => 'Chỉ có thể gia hạn khi sách đang trong trạng thái đang mượn (không áp dụng khi đã quá hạn).'], 422);
        }

        if ($borrowRecord->renewed_count >= BorrowRecord::MAX_RENEWALS) {
            return response()->json(['message' => 'Bạn đã sử dụng hết số lần gia hạn cho phép (tối đa '.BorrowRecord::MAX_RENEWALS.' lần).'], 422);
        }

        Reservation::syncQueue($borrowRecord->book_id);

        $hasWaitingReservation = Reservation::where('book_id', $borrowRecord->book_id)
            ->where('status', Reservation::STATUS_WAITING)
            ->exists();

        if ($hasWaitingReservation) {
            return response()->json(['message' => 'Không thể gia hạn vì đang có độc giả khác đặt trước cuốn sách này.'], 422);
        }

        $borrowRecord->update([
            'due_date' => $borrowRecord->due_date->addDays(BorrowRecord::RENEWAL_EXTRA_DAYS),
            'renewed_count' => $borrowRecord->renewed_count + 1,
        ]);

        return response()->json(['message' => 'Gia hạn thành công.', 'borrow_record' => $borrowRecord->fresh(['book'])]);
    }

    /**
     * UC18 - Nhân viên/Admin xác nhận trả sách: cộng lại số lượng, chuyển trạng thái Đã trả.
     * Nếu trả trễ hạn, tự động tính phí phạt theo số ngày quá hạn.
     * Sách trả về được ưu tiên cho độc giả đang đứng đầu hàng chờ đặt trước (xem store()).
     */
    public function returnBook(Request $request, BorrowRecord $borrowRecord)
    {
        BorrowRecord::syncOverdueStatuses();
        $borrowRecord->refresh();

        if (! in_array($borrowRecord->status, [BorrowRecord::STATUS_BORROWED, BorrowRecord::STATUS_OVERDUE], true)) {
            return response()->json(['message' => 'Giao dịch này không ở trạng thái đang mượn hoặc quá hạn.'], 422);
        }

        $fine = DB::transaction(function () use ($borrowRecord) {
            // khoá phiếu rồi kiểm tra lại: nếu người khác vừa nhận trả thì không cộng kho lần nữa
            $status = $this->lockRecord($borrowRecord)->status;
            if (! in_array($status, [BorrowRecord::STATUS_BORROWED, BorrowRecord::STATUS_OVERDUE], true)) {
                return false;
            }

            Book::where('id', $borrowRecord->book_id)->lockForUpdate()->increment('available_quantity');

            $wasOverdue = $status === BorrowRecord::STATUS_OVERDUE;
            $today = now()->toDateString();

            $borrowRecord->update([
                'status' => BorrowRecord::STATUS_RETURNED,
                'return_date' => $today,
            ]);

            $fine = null;
            if ($wasOverdue) {
                $overdueDays = max(1, $borrowRecord->due_date->diffInDays(now()));
                $fine = Fine::create([
                    'borrow_record_id' => $borrowRecord->id,
                    'amount' => $overdueDays * Fine::FINE_PER_DAY,
                    'reason' => "Trả sách trễ hạn {$overdueDays} ngày",
                    'status' => Fine::STATUS_UNPAID,
                ]);
            }

            return $fine;
        });

        if ($fine === false) {
            return response()->json(['message' => 'Phiếu này vừa được người khác xử lý.'], 422);
        }

        return response()->json([
            'message' => $fine
                ? 'Xác nhận trả sách thành công. Độc giả trả trễ hạn nên phát sinh phí phạt.'
                : 'Xác nhận trả sách thành công.',
            'borrow_record' => $borrowRecord->fresh(['user', 'book', 'fines']),
        ]);
    }
}
