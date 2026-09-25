<?php

namespace App\Http\Resources;

use App\Models\ChatbotOption;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Support\Collection;

/** A single option resolved to one locale, ready for the assistant UI. */
class ChatbotOptionResource extends JsonResource
{
    public function __construct($resource, private readonly string $locale = 'en')
    {
        parent::__construct($resource);
    }

    /** @param  Collection<int, ChatbotOption>  $options */
    public static function tree(Collection $options, string $locale): array
    {
        return $options->map(fn (ChatbotOption $o) => (new self($o, $locale))->toArray(request()))->all();
    }

    public function toArray(Request $request): array
    {
        $children = $this->relationLoaded('activeChildrenRecursive') ? $this->activeChildrenRecursive : collect();

        return [
            'id' => (string) $this->id,
            'label' => ChatbotOption::translate($this->label, $this->locale),
            'hint' => ChatbotOption::translate($this->hint, $this->locale),
            'icon' => $this->icon,
            'to' => $this->route,
            'children' => self::tree($children, $this->locale),
        ];
    }
}
