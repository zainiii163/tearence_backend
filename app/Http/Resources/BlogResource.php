<?php

namespace App\Http\Resources;

use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Class BlogResource
 *
 * @OA\Schema(
 *  @OA\Xml(name="BlogResource")
 * )
 */
class BlogResource extends JsonResource
{
    /**
     * @OA\Property(property="blog_id", type="integer", format="integer"),
     * @OA\Property(property="title", type="string", format="string"),
     * @OA\Property(property="slug", type="string", format="string"),
     * @OA\Property(property="keywords", type="string", format="string"),
     * @OA\Property(property="content", type="string", format="string"),
     * @OA\Property(property="image", type="string", format="string"),
     * @OA\Property(property="status", type="string", format="string"),
     * @OA\Property(property="created_at", type="string", format="string"),
     * @OA\Property(property="updated_at", type="string", format="string"),
     */
    public function toArray($request)
    {
        $data = parent::toArray($request);
        $data['image'] = $this->image_url ?: ($data['image'] ?? null);

        return $data;
    }
}
