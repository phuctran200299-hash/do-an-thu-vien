<?php

namespace Tests\Feature;

use App\Models\Book;
use App\Models\BorrowRecord;
use App\Models\Reservation;
use App\Models\Role;

class ReservationHoldTest extends ApiTestCase
{
    private function newBook(array $attributes = []): Book
    {
        return Book::create(array_merge(['title' => 'Sách thử', 'quantity' => 3, 'available_quantity' => 1], $attributes));
    }

    private function reserve(Book $book): Reservation
    {
        return Reservation::create(['user_id' => $this->makeUser()->id, 'book_id' => $book->id, 'status' => Reservation::STATUS_WAITING]);
    }

    public function test_expired_hold_passes_turn_to_next_reader(): void
    {
        $book = $this->newBook();
        $first = $this->reserve($book);
        $second = $this->reserve($book);

        Reservation::syncQueue();
        $this->assertNotNull($first->refresh()->expires_at);
        $this->assertNull($second->refresh()->expires_at);

        $this->travel(Reservation::HOLD_DAYS + 1)->days();
        $this->artisan('reservations:sync')->assertSuccessful();

        $this->assertSame(Reservation::STATUS_EXPIRED, $first->refresh()->status);
        $this->assertSame(Reservation::STATUS_WAITING, $second->refresh()->status);
        $this->assertTrue($second->expires_at->isFuture());
    }

    public function test_pending_borrow_request_keeps_the_hold(): void
    {
        $book = $this->newBook();
        $reservation = $this->reserve($book);
        Reservation::syncQueue();
        BorrowRecord::create([
            'user_id' => $reservation->user_id, 'book_id' => $book->id, 'status' => BorrowRecord::STATUS_PENDING,
            'borrow_date' => now()->toDateString(), 'due_date' => now()->addDays(14)->toDateString(),
        ]);

        $this->travel(Reservation::HOLD_DAYS + 1)->days();
        Reservation::syncQueue();

        $this->assertSame(Reservation::STATUS_WAITING, $reservation->refresh()->status);
    }

    public function test_staff_can_lend_out_of_order_and_record_fee(): void
    {
        $book = $this->newBook(['borrow_fee' => 5000]);
        $first = $this->reserve($book);
        $second = $this->reserve($book);

        $this->actingAsRole(Role::STAFF);
        $this->putJson("/api/reservations/{$second->id}/lend")->assertOk();

        $this->assertSame(Reservation::STATUS_DONE, $second->refresh()->status);
        $this->assertSame(0, $book->refresh()->available_quantity);
        $this->assertDatabaseHas('borrow_records', ['user_id' => $second->user_id, 'status' => BorrowRecord::STATUS_BORROWED]);
        $this->assertDatabaseHas('payments', ['user_id' => $second->user_id, 'payment_status' => 'paid']);

        // bấm lần nữa, hoặc hết bản, đều bị từ chối và không trừ kho thêm
        $this->putJson("/api/reservations/{$second->id}/lend")->assertStatus(422);
        $this->putJson("/api/reservations/{$first->id}/lend")->assertStatus(422);
        $this->assertSame(0, $book->refresh()->available_quantity);
    }

    public function test_only_staff_can_intervene_and_removing_moves_queue_up(): void
    {
        $book = $this->newBook();
        $first = $this->reserve($book);
        $second = $this->reserve($book);

        $this->actingAsRole();
        $this->putJson("/api/reservations/{$first->id}/remove")->assertForbidden();
        $this->putJson("/api/reservations/{$first->id}/lend")->assertForbidden();

        $this->actingAsRole(Role::ADMIN);
        $this->putJson("/api/reservations/{$first->id}/remove")->assertOk();
        $this->getJson('/api/reservations?status=cho_sach')->assertJsonPath('counts.cho_sach', 1)->assertJsonPath('counts.da_huy', 1);

        $this->assertSame(Reservation::STATUS_CANCELLED, $first->refresh()->status);
        $this->assertNotNull($second->refresh()->expires_at);
    }

    public function test_book_list_and_detail_agree_on_stock(): void
    {
        $book = $this->newBook(['available_quantity' => 2]);
        $this->reserve($book);
        $this->reserve($book);
        $this->reserve($book);

        $this->getJson('/api/books')->assertOk()
            ->assertJsonPath('data.0.available_quantity', 2)
            ->assertJsonPath('data.0.borrowable_quantity', 0);
        $this->getJson("/api/books/{$book->id}")->assertOk()->assertJsonPath('book.borrowable_quantity', 0);
    }

    public function test_hold_is_paused_while_book_is_not_offered(): void
    {
        $book = $this->newBook();
        $reservation = $this->reserve($book);
        Reservation::syncQueue();
        $book->update(['status' => Book::STATUS_DAMAGED]);

        // sách hỏng quá cả thời hạn: độc giả không mượn được nên không bị mất lượt
        $this->travel(Reservation::HOLD_DAYS + 1)->days();
        Reservation::syncQueue();
        $this->assertSame(Reservation::STATUS_WAITING, $reservation->refresh()->status);
        $this->assertNull($reservation->expires_at);

        \Laravel\Sanctum\Sanctum::actingAs($reservation->user);
        $this->getJson('/api/my-reservations')->assertJsonPath('reservations.0.can_borrow', false);
        $this->getJson("/api/books/{$book->id}")->assertJsonPath('my_reservation.can_borrow', false);

        $book->update(['status' => Book::STATUS_AVAILABLE]);
        Reservation::syncQueue();
        $this->assertTrue($reservation->refresh()->expires_at->isFuture());
    }

    public function test_partial_book_data_does_not_report_out_of_stock(): void
    {
        $this->newBook();
        $this->assertNull(Book::query()->select('id', 'title')->first()->borrowable_quantity);
    }
}
