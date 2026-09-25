<?php

namespace App\Http\Resources;

use App\Models\ChatbotOption;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Support\Collection;

/** An option with every translation intact, for the admin editor. */
class AdminChatbotOptionResource extends JsonResource
{
    /** @param  Collection<int, ChatbotOption>  $options */
    public static function tree(Collection $options): array
    {
        return $options->map(fn (ChatbotOption $o) => (new self($o))->toArray(request()))->all();
    }

    public function toArray(Request $request): array
    {
        $children = $this->relationLoaded('childrenRecursive') ? $this->childrenRecursive : collect();

        return [
            'id' => (string) $this->id,
            'parent_id' => $this->parent_id ? (string) $this->parent_id : null,
            'role' => $this->role,
            'label' => (object) ($this->label ?? []),
            'hint' => (object) ($this->hint ?? []),
            'icon' => $this->icon,
            'route' => $this->route,
            'sort_order' => (int) $this->sort_order,
            'is_active' => (bool) $this->is_active,
            'children' => self::tree($children),
        ];
    }
}
