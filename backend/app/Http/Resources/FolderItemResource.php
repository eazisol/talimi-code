<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class FolderItemResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'folder_id' => $this->folder_id,
            'summary_id' => $this->summary_id,
            'text' => $this->text,
            'source' => $this->source,
            'created_at' => $this->created_at,
        ];
    }
}
