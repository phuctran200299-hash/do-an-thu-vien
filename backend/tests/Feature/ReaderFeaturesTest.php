<?php

namespace Tests\Feature;

use App\Models\BorrowRecord;
use App\Models\Reservation;
use App\Models\Role;
use Laravel\Sanctum\Sanctum;

class ReaderFeaturesTest extends ApiTestCase
{
    private function borrowAndApprove($reader, $book): int
    {
        Sanctum::actingAs($reader);
        $id = $this->postJson('/api/borrow-requests', ['book_id' => $book->id])->json('borrow_record.id');
        Sanctum::actingAs($this->makeUser(Role::STAFF));
        $this->putJson("/api/borrow-requests/{$id}/approve")->assertOk();

        return $id;
    }

    public function test_favorites_add_list_remove(): void
    {
        $book = $this->makeBook();
        $this->actingAsRole();

        $this->postJson('/api/favorites', ['book_id' => $book->id])->assertCreated();
        $this->postJson('/api/favorites', ['book_id' => $book->id])->assertCreated();
        $this->getJson('/api/favorites')->assertOk()->assertJsonCount(1, 'favorites');
        $this->deleteJson("/api/favorites/{$book->id}")->assertOk();
        $this->getJson('/api/favorites')->assertJsonCount(0, 'favorites');
    }

    public function test_review_requires_real_borrow_and_updates_avg_rating(): void
    {
        $book = $this->makeBook();
        $reader = $this->actingAsRole();

        $this->postJson("/api/books/{$book->id}/reviews", ['rating' => 5])->assertStatus(422);

        // chỉ mới gửi yêu cầu (chưa được duyệt) thì chưa được đánh giá
        $this->postJson('/api/borrow-requests', ['book_id' => $book->id])->assertCreated();
        $this->postJson("/api/books/{$book->id}/reviews", ['rating' => 5])->assertStatus(422);

        $id = BorrowRecord::first()->id;
        Sanctum::actingAs($this->makeUser(Role::STAFF));
        $this->putJson("/api/borrow-requests/{$id}/approve")->assertOk();

        Sanctum::actingAs($reader);
        $this->postJson("/api/books/{$book->id}/reviews", ['rating' => 6])->assertStatus(422);
        $this->postJson("/api/books/{$book->id}/reviews", ['rating' => 4, 'comment' => 'Hay'])->assertCreated();
        $this->assertEquals(4.0, (float) $book->fresh()->avg_rating);

        $this->getJson("/api/books/{$book->id}/reviews")->assertOk()->assertJsonCount(1, 'reviews');
        $this->deleteJson("/api/books/{$book->id}/reviews")->assertOk();
        $this->assertEquals(0.0, (float) $book->fresh()->avg_rating);
    }

    public function test_reservation_queue_priority_and_borrow(): void
    {
        $book = $this->makeBook(['quantity' => 1]);
        $first = $this->makeUser();
        $second = $this->makeUser();
        $third = $this->makeUser();

        Sanctum::actingAs($second);
        $this->postJson('/api/reservations', ['book_id' => $book->id])->assertStatus(422);

        $borrowId = $this->borrowAndApprove($first, $book);

        Sanctum::actingAs($second);
        $this->postJson('/api/reservations', ['book_id' => $book->id])->assertCreated();
        $this->postJson('/api/reservations', ['book_id' => $book->id])->assertStatus(422);
        Sanctum::actingAs($third);
        $this->postJson('/api/reservations', ['book_id' => $book->id])->assertCreated();

        Sanctum::actingAs($this->makeUser(Role::STAFF));
        $this->putJson("/api/borrow-requests/{$borrowId}/return")->assertOk();
        $this->getJson('/api/reservations')->assertOk()->assertJsonPath('total', 2);

        // sách vừa được trả: người thứ 3 (chưa đến lượt) và người chưa đặt trước đều không được chen ngang
        Sanctum::actingAs($third);
        $this->postJson('/api/borrow-requests', ['book_id' => $book->id])->assertStatus(400);
        Sanctum::actingAs($this->makeUser());
        $this->postJson('/api/borrow-requests', ['book_id' => $book->id])->assertStatus(400);

        // người đứng đầu hàng chờ mượn được; lượt đặt trước chỉ hoàn tất khi yêu cầu được xác nhận
        Sanctum::actingAs($second);
        $this->getJson('/api/my-reservations')
            ->assertJsonPath('reservations.0.status', Reservation::STATUS_WAITING)
            ->assertJsonPath('reservations.0.position', 1)
            ->assertJsonPath('reservations.0.can_borrow', true);
        $recordId = $this->postJson('/api/borrow-requests', ['book_id' => $book->id])->assertCreated()->json('borrow_record.id');
        $this->getJson('/api/my-reservations')->assertJsonPath('reservations.0.status', Reservation::STATUS_WAITING);

        Sanctum::actingAs($this->makeUser(Role::STAFF));
        $this->putJson("/api/borrow-requests/{$recordId}/approve")->assertOk();

        Sanctum::actingAs($second);
        $this->getJson('/api/my-reservations')->assertJsonPath('reservations.0.status', Reservation::STATUS_DONE);

        // người thứ 3 giờ đứng đầu hàng chờ nhưng sách đã hết nên chưa mượn được
        Sanctum::actingAs($third);
        $this->getJson('/api/my-reservations')
            ->assertJsonPath('reservations.0.position', 1)
            ->assertJsonPath('reservations.0.can_borrow', false);
    }

    public function test_cancelling_reservation_moves_queue_up(): void
    {
        $book = $this->makeBook(['quantity' => 1]);
        $first = $this->makeUser();
        $second = $this->makeUser();
        $third = $this->makeUser();

        $borrowId = $this->borrowAndApprove($first, $book);
        foreach ([$second, $third] as $u) {
            Sanctum::actingAs($u);
            $this->postJson('/api/reservations', ['book_id' => $book->id])->assertCreated();
        }
        Sanctum::actingAs($this->makeUser(Role::STAFF));
        $this->putJson("/api/borrow-requests/{$borrowId}/return")->assertOk();

        Sanctum::actingAs($second);
        $secondId = Reservation::where('user_id', $second->id)->value('id');
        $this->putJson("/api/reservations/{$secondId}/cancel")->assertOk();
        $this->putJson("/api/reservations/{$secondId}/cancel")->assertStatus(422);

        // người thứ 3 tự được dồn lên đầu hàng và mượn được ngay
        Sanctum::actingAs($third);
        $this->getJson("/api/books/{$book->id}")
            ->assertJsonPath('my_reservation.position', 1)
            ->assertJsonPath('my_reservation.can_borrow', true);
        $this->postJson('/api/borrow-requests', ['book_id' => $book->id])->assertCreated();
    }

    public function test_rejected_request_keeps_place_in_queue(): void
    {
        $book = $this->makeBook(['quantity' => 1]);
        $first = $this->makeUser();
        $second = $this->makeUser();

        $borrowId = $this->borrowAndApprove($first, $book);
        Sanctum::actingAs($second);
        $this->postJson('/api/reservations', ['book_id' => $book->id])->assertCreated();
        Sanctum::actingAs($this->makeUser(Role::STAFF));
        $this->putJson("/api/borrow-requests/{$borrowId}/return")->assertOk();

        Sanctum::actingAs($second);
        $recordId = $this->postJson('/api/borrow-requests', ['book_id' => $book->id])->assertCreated()->json('borrow_record.id');
        Sanctum::actingAs($this->makeUser(Role::STAFF));
        $this->putJson("/api/borrow-requests/{$recordId}/reject")->assertOk();

        Sanctum::actingAs($second);
        $this->getJson("/api/books/{$book->id}")->assertJsonPath('my_reservation.can_borrow', true);
        $this->postJson('/api/borrow-requests', ['book_id' => $book->id])->assertCreated();
    }

    public function test_book_with_free_copies_beyond_queue_can_be_borrowed_by_anyone(): void
    {
        $book = $this->makeBook(['quantity' => 2]);
        $a = $this->makeUser();
        $b = $this->makeUser();
        $c = $this->makeUser();
        $d = $this->makeUser();

        $recordA = $this->borrowAndApprove($a, $book);
        $this->borrowAndApprove($b, $book);
        Sanctum::actingAs($c);
        $this->postJson('/api/reservations', ['book_id' => $book->id])->assertCreated();

        // trả 1 bản: 1 bản còn lại nhưng đã có 1 người xếp hàng -> người chưa đặt trước không mượn được
        Sanctum::actingAs($this->makeUser(Role::STAFF));
        $this->putJson("/api/borrow-requests/{$recordA}/return")->assertOk();
        Sanctum::actingAs($d);
        $this->getJson("/api/books/{$book->id}")->assertJsonPath('book.borrowable_quantity', 0)->assertJsonPath('book.reserved_quantity', 1);
        $this->postJson('/api/borrow-requests', ['book_id' => $book->id])->assertStatus(400);
        // đặt trước được (chưa có ai vượt qua)
        $this->postJson('/api/reservations', ['book_id' => $book->id])->assertCreated();

        Sanctum::actingAs($c);
        $this->postJson('/api/borrow-requests', ['book_id' => $book->id])->assertCreated();
    }

    public function test_approval_respects_queue_priority(): void
    {
        $book = $this->makeBook(['quantity' => 2]);
        $a = $this->makeUser();
        $b = $this->makeUser();
        $waiting = $this->makeUser();
        $x = $this->makeUser();
        $y = $this->makeUser();

        $recordA = $this->borrowAndApprove($a, $book);
        $this->borrowAndApprove($b, $book);
        Sanctum::actingAs($waiting);
        $this->postJson('/api/reservations', ['book_id' => $book->id])->assertCreated();
        Sanctum::actingAs($this->makeUser(Role::STAFF));
        $this->putJson("/api/borrow-requests/{$recordA}/return")->assertOk();

        // 1 bản còn lại đã dành cho người đang chờ: hai độc giả chưa đặt trước đều bị chặn ngay từ khi gửi yêu cầu
        foreach ([$x, $y] as $u) {
            Sanctum::actingAs($u);
            $this->postJson('/api/borrow-requests', ['book_id' => $book->id])->assertStatus(400);
        }

        // người chờ mượn xong thì sách hết, các yêu cầu khác không thể xác nhận
        Sanctum::actingAs($waiting);
        $recordW = $this->postJson('/api/borrow-requests', ['book_id' => $book->id])->assertCreated()->json('borrow_record.id');
        Sanctum::actingAs($this->makeUser(Role::STAFF));
        $this->putJson("/api/borrow-requests/{$recordW}/approve")->assertOk();
        $this->assertSame(0, $book->fresh()->available_quantity);
    }

    public function test_approve_blocks_request_that_no_longer_has_priority(): void
    {
        $book = $this->makeBook(['quantity' => 2]);
        $outsider = $this->makeUser();
        $waiting = $this->makeUser();

        // yêu cầu của người chưa đặt trước được gửi khi sách còn dư và chưa có ai xếp hàng
        Sanctum::actingAs($outsider);
        $recordO = $this->postJson('/api/borrow-requests', ['book_id' => $book->id])->assertCreated()->json('borrow_record.id');

        // sau đó hết sạch bản, một độc giả xếp hàng chờ; rồi có 1 bản được trả về (kho chỉ còn 1)
        $book->update(['available_quantity' => 0]);
        Sanctum::actingAs($waiting);
        $this->postJson('/api/reservations', ['book_id' => $book->id])->assertCreated();
        $book->update(['available_quantity' => 1]);

        // bản duy nhất phải dành cho người đang chờ, nhân viên không thể xác nhận cho người chen ngang
        Sanctum::actingAs($this->makeUser(Role::STAFF));
        $this->putJson("/api/borrow-requests/{$recordO}/approve")->assertStatus(422);
        $this->assertSame(1, $book->fresh()->available_quantity);
    }

    public function test_cannot_renew_while_someone_is_waiting(): void
    {
        $book = $this->makeBook(['quantity' => 1]);
        $first = $this->makeUser();
        $second = $this->makeUser();

        $borrowId = $this->borrowAndApprove($first, $book);
        Sanctum::actingAs($second);
        $this->postJson('/api/reservations', ['book_id' => $book->id])->assertCreated();

        Sanctum::actingAs($first);
        $this->putJson("/api/borrow-requests/{$borrowId}/renew")->assertStatus(422);
    }

    public function test_ai_recommendations_exclude_already_borrowed(): void
    {
        $borrowed = $this->makeBook();
        $other = $this->makeBook();
        $reader = $this->makeUser();
        $this->borrowAndApprove($reader, $borrowed);

        Sanctum::actingAs($reader);
        $ids = collect($this->getJson('/api/ai/recommendations')->assertOk()->json('results'))->pluck('book.id');
        $this->assertTrue($ids->contains($other->id));
        $this->assertFalse($ids->contains($borrowed->id));
    }
}
