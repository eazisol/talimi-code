<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class QuizQuestionResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $isOwner = $request->user()?->id === $this->quiz->user_id;

        return [
            'id' => $this->id,
            'question' => $this->question,
            'options' => $this->options,
            'correct_index' => $this->when($isOwner, $this->correct_index),
            'explanation' => $this->when($isOwner, $this->explanation),
        ];
    }
}
