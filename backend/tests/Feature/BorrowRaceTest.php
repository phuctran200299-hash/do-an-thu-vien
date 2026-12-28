<?php

namespace Tests\Feature;

use App\Http\Controllers\Api\BorrowController;
use App\Models\Book;
use App\Models\BorrowRecord;
use App\Models\Role;
use Illuminate\Http\Request;

/** Hai người cùng thao tác trên một phiếu: cả hai đã đọc phiếu trước khi ai kịp ghi. */
class BorrowRaceTest extends ApiTestCase
{
    /** @return array{0: BorrowRecord, 1: BorrowRecord, 2: Book, 3: Request} */
    private function twoReaders(string $status, int $available): array
    {
        $book = Book::create(['title' => 'x', 'quantity' => 3, 'available_quantity' => $available, 'borrow_fee' => 0, 'status' => 'available']);
        $reader = $this->makeUser(Role::READER);
        $record = BorrowRecord::create([
            'user_id' => $reader->id, 'book_id' => $book->id, 'status' => $status,
            'borrow_date' => now(), 'due_date' => now()->addDays(14),
        ]);
        $request = Request::create('/', 'PUT');
        $request->setUserResolver(fn () => $reader);

        return [BorrowRecord::find($record->id), BorrowRecord::find($record->id), $book, $request];
    }

    public function test_reject_and_cancel_after_approve_are_refused(): void
    {
        foreach (['reject', 'cancel'] as $action) {
            [$first, $stale, $book, $request] = $this->twoReaders(BorrowRecord::STATUS_PENDING, 3);
            $controller = app(BorrowController::class);

            $this->assertSame(200, $controller->approve($request, $first)->status());
            $this->assertSame(422, $controller->$action($request, $stale)->status());
            $this->assertSame(BorrowRecord::STATUS_BORROWED, $first->fresh()->status);
            $this->assertSame(2, $book->fresh()->available_quantity);
        }
    }

    public function test_returning_twice_adds_stock_only_once(): void
    {
        [$first, $second, $book, $request] = $this->twoReaders(BorrowRecord::STATUS_BORROWED, 2);
        // returnBook tự đọc lại ở đầu hàm; tắt đi để giả lập request thứ hai đã đọc trước khi request đầu lưu
        $stale = new class extends BorrowRecord
        {
            protected $table = 'borrow_records';

            public function refresh()
            {
                return $this;
            }

            public function getForeignKey()
            {
                return 'borrow_record_id';
            }
        };
        $stale->setRawAttributes($second->getAttributes(), true);
        $stale->exists = true;
        $controller = app(BorrowController::class);

        $this->assertSame(200, $controller->returnBook($request, $first)->status());
        $this->assertSame(422, $controller->returnBook($request, $stale)->status());
        $this->assertSame(3, $book->fresh()->available_quantity);
    }
}
