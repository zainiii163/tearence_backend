<?php

namespace App\Models;

use App\Helpers\FileUploadHelper;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Str;

class Blog extends Model
{
    use HasFactory;
    use SoftDeletes;

    protected $guarded = [];

    protected $table = 'blog';

    protected $primaryKey = 'blog_id';

    protected $appends = ['image_url'];

    public function getImageUrlAttribute(): string
    {
        $image = $this->attributes['image'] ?? null;
        if ($image === null || $image === '') {
            return '';
        }

        $fileUpload = new FileUploadHelper();
        if (str_contains($image, '/uploads/images/blog')) {
            $path = str_replace('/uploads/images/blog', '', $image);
        } elseif (str_contains($image, 'blog/')) {
            $path = str_replace('blog/', '', $image);
        } else {
            $path = $image;
        }

        return $fileUpload->getFile($path, 'blog');
    }

    public static function boot()
    {
        parent::boot();

        static::creating(function (Blog $blog) {
            if (! empty($blog->slug)) {
                return;
            }

            $title = trim((string) ($blog->title ?? ''));
            if ($title === '') {
                return;
            }

            $base = Str::slug($title);
            $slug = $base;
            $suffix = 1;

            while (static::withTrashed()->where('slug', $slug)->exists()) {
                $slug = $base.'-'.$suffix;
                $suffix++;
            }

            $blog->slug = $slug;
        });
    }
}
