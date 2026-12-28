<?php

namespace Tests\Feature;

use App\Models\Book;
use App\Models\BorrowRecord;
use App\Models\Category;
use App\Models\Fine;
use App\Models\Role;
use Illuminate\Http\UploadedFile;

class RegressionTest extends ApiTestCase
{
    private function book(array $extra = []): Book
    {
        return Book::create(array_merge([
            'category_id' => Category::firstOrCreate(['name' => 'Thử nghiệm'])->id,
            'title' => 'Sách thử', 'quantity' => 3, 'available_quantity' => 3, 'borrow_fee' => 0, 'status' => 'available',
        ], $extra));
    }

    private function record(Book $book, string $status): BorrowRecord
    {
        return BorrowRecord::create([
            'user_id' => $this->makeUser(Role::READER)->id, 'book_id' => $book->id,
            'borrow_date' => '2026-01-01', 'due_date' => '2026-01-15', 'status' => $status,
        ]);
    }

    public function test_quantity_cannot_drop_below_copies_on_loan(): void
    {
        $book = $this->book(['available_quantity' => 1]);
        $this->makeUser(Role::ADMIN);
        $this->actingAs($this->makeUser(Role::ADMIN), 'sanctum')
            ->putJson("/api/books/{$book->id}", ['quantity' => 1])->assertStatus(422);
    }

    public function test_cannot_approve_damaged_book_or_delete_book_with_unpaid_fine(): void
    {
        $book = $this->book(['status' => 'damaged']);
        $pending = $this->record($book, BorrowRecord::STATUS_PENDING);
        $returned = $this->record($book, BorrowRecord::STATUS_RETURNED);
        Fine::create(['borrow_record_id' => $returned->id, 'amount' => 3000, 'reason' => 'Trễ', 'status' => Fine::STATUS_UNPAID]);
        $admin = $this->makeUser(Role::ADMIN);

        $this->actingAs($admin, 'sanctum')->putJson("/api/borrow-requests/{$pending->id}/approve")->assertStatus(422);
        $pending->update(['status' => BorrowRecord::STATUS_CANCELLED]);
        $this->actingAs($admin, 'sanctum')->deleteJson("/api/books/{$book->id}")->assertStatus(422);
    }

    public function test_cannot_reserve_a_book_already_held(): void
    {
        $book = $this->book(['available_quantity' => 0]);
        $record = $this->record($book, BorrowRecord::STATUS_BORROWED);
        $this->actingAs($record->user, 'sanctum')
            ->postJson('/api/reservations', ['book_id' => $book->id])->assertStatus(422);
    }

    public function test_locking_account_revokes_tokens(): void
    {
        $reader = $this->makeUser(Role::READER);
        $reader->createToken('t');
        $this->actingAs($this->makeUser(Role::ADMIN), 'sanctum')
            ->putJson("/api/admin/users/{$reader->id}/toggle-active")->assertOk();
        $this->assertSame(0, $reader->tokens()->count());
    }

    public function test_admin_uploads_image_and_sets_author_photo(): void
    {
        $admin = $this->makeUser(Role::ADMIN);
        $url = $this->actingAs($admin, 'sanctum')
            ->postJson('/api/uploads/image', ['image' => UploadedFile::fake()->create('a.png', 10, 'image/png')])
            ->assertCreated()->json('url');
        $path = public_path('uploads/'.basename($url));

        try {
            $this->assertFileExists($path);
            $this->actingAs($admin, 'sanctum')->postJson('/api/authors', ['name' => 'A', 'image' => $url])
                ->assertCreated()->assertJsonPath('author.image', $url);
            $this->assertDatabaseHas('authors', ['image' => 'uploads/'.basename($url)]);
            $this->actingAs($admin, 'sanctum')
                ->postJson('/api/uploads/image', ['image' => UploadedFile::fake()->create('a.php', 10)])
                ->assertStatus(422);
        } finally {
            @unlink($path);
        }
    }

    public function test_blank_or_oversized_input_does_not_crash(): void
    {
        $this->actingAs($this->makeUser(Role::ADMIN), 'sanctum');
        $base = ['title' => 'S', 'quantity' => 1];
        $id = $this->postJson('/api/books', ['borrow_fee' => 0, 'status' => null] + $base)->assertCreated()->json('book.id');
        $this->putJson("/api/books/{$id}", ['status' => null])->assertOk();

        // phí mượn bắt buộc, là số nguyên không âm và là bội số của 1.000; sửa sách cũng kiểm tra như thêm
        foreach ([null, '', -1000, 1500, 'abc', 2000.5] as $fee) {
            $this->postJson('/api/books', ['borrow_fee' => $fee] + $base)->assertStatus(422)->assertJsonValidationErrors('borrow_fee');
            $this->putJson("/api/books/{$id}", ['borrow_fee' => $fee])->assertStatus(422)->assertJsonValidationErrors('borrow_fee');
        }
        $this->putJson("/api/books/{$id}", ['borrow_fee' => 5000])->assertOk();
        $this->putJson("/api/books/{$id}", ['title' => ''])->assertStatus(422)->assertJsonValidationErrors('title');
        foreach (['quantity' => 99999999999, 'borrow_fee' => 999999999999, 'description' => str_repeat('a', 70000)] as $key => $value) {
            $this->postJson('/api/books', [$key => $value] + $base)->assertStatus(422);
        }
        $this->getJson('/api/books?per_page=-5')->assertOk();
        $this->deleteJson('/api/favorites/abc')->assertNotFound();
        $this->getJson('/api/admin/statistics?from=abc')->assertStatus(422);
    }

    public function test_dates_are_plain_and_errors_are_vietnamese(): void
    {
        $record = $this->record($this->book(), BorrowRecord::STATUS_PENDING);
        $this->assertSame('2026-01-15', $record->fresh()->toArray()['due_date']);
        $this->postJson('/api/register', [])->assertJsonPath('errors.email.0', 'Vui lòng nhập email.');
    }
}
