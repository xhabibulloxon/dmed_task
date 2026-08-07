<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\Storage;

class ImageFile extends Model
{
    use HasFactory;

    protected $fillable = [
        'hash',
        'disk',
        'path',
        'mime',
        'size',
        'original_size',
        'width',
        'height',
        'status',
    ];

    protected function casts(): array
    {
        return [
            'size' => 'integer',
            'original_size' => 'integer',
            'width' => 'integer',
            'height' => 'integer',
        ];
    }

    public function images(): HasMany
    {
        return $this->hasMany(Image::class);
    }

    public function isProcessed(): bool
    {
        return $this->status === 'processed';
    }

    public function stream()
    {
        return Storage::disk($this->disk)->readStream($this->path);
    }

    public function deleteFromDisk(): void
    {
        Storage::disk($this->disk)->delete($this->path);
    }
}
