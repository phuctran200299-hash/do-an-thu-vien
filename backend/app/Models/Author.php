<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;

class Author extends Model
{
    use HasFactory;

    protected $fillable = ['name', 'biography', 'image'];

    /** Lưu đường dẫn tương đối trong thư mục public, trả về URL đầy đủ (giống ảnh bìa sách). */
    protected function image(): Attribute
    {
        return Attribute::make(
            get: fn (?string $value) => $value && ! preg_match('#^https?://#i', $value) ? url($value) : $value,
            set: fn (?string $value) => $value ? preg_replace('#^'.preg_quote(url('/'), '#').'/#', '', $value) : null,
        );
    }

    public function books(): BelongsToMany
    {
        return $this->belongsToMany(Book::class, 'book_author');
    }
}
