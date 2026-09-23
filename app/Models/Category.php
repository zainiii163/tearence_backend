<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

class Category extends Model
{
    use HasFactory;

    /**
     * The database table used by the model.
     *
     * @var string
     */
    protected $table = 'category';

    protected $primaryKey = 'category_id';

    protected $fillable = [
        'name',
        'slug', 
        'description',
        'is_active',
        'sort_order',
        'parent_id',
        'filter_config',
        'posting_form_config',
        'icon',
        'icon_color',
        'image',
        'page_title',
        'page_meta_description',
    ];

    protected $appends = [
        'image_url',
    ];

    protected $casts = [
        'filter_config' => 'array',
        'posting_form_config' => 'array',
        'is_active' => 'boolean',
    ];

    public function getImageUrlAttribute(): ?string
    {
        $raw = $this->image ?: null;
        if ($raw && (str_contains($raw, '/') || str_starts_with($raw, 'http') || preg_match('/\.(jpe?g|png|gif|webp|svg)/i', $raw))) {
            return \App\Helpers\MediaUrlHelper::resolve($raw);
        }

        $icon = $this->icon ?: null;
        if ($icon && (str_contains($icon, '/') || str_starts_with($icon, 'http') || preg_match('/\.(jpe?g|png|gif|webp|svg)/i', $icon))) {
            return \App\Helpers\MediaUrlHelper::resolve($icon);
        }

        return null;
    }
    public function childs() {
        return $this->hasMany(Category::class, 'parent_id', 'category_id') ;
    }

    public function parent() {
        return $this->belongsTo(Category::class, 'parent_id', 'category_id');
    }

    /**
     * Get default filter configuration for this category
     */
    public function getDefaultFilterConfig(): array
    {
        return $this->filter_config ?? [
            'price_range' => true,
            'location' => true,
            'date_posted' => true,
            'sort_options' => ['newest', 'oldest', 'price_low', 'price_high', 'relevance'],
        ];
    }

    /**
     * Get the featured adverts for the category.
     */
    public function featuredAdverts()
    {
        return $this->hasMany(FeaturedAdvert::class, 'category_id', 'category_id');
    }

    /**
     * Categories for pickers/dropdowns — one row per slug (DB may contain duplicate seeds).
     */
    public static function uniqueForPicker(array $columns = ['category_id', 'name', 'slug', 'parent_id']): Collection
    {
        return static::query()
            ->orderBy('category_id')
            ->get($columns)
            ->unique(fn (self $category) => $category->slug ?: Str::slug((string) $category->name))
            ->sortBy('name', SORT_NATURAL | SORT_FLAG_CASE)
            ->values();
    }
}
