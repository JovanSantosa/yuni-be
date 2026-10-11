<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class FaqResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $isAdmin = $request->is('api/admin/*') || $request->is('admin/*');

        $data = [
            'id' => $this->id,
            'question' => $this->question_localized,
            'answer' => $this->answer_localized,
            'order' => $this->order,
        ];

        if ($isAdmin) {
            $data['raw_question'] = $this->parseJsonOrString($this->question);
            $data['raw_answer'] = $this->parseJsonOrString($this->answer);
            $data['is_active'] = (bool)$this->is_active;
        }

        return $data;
    }

    private function parseJsonOrString(mixed $value): mixed
    {
        if (is_string($value) && str_starts_with(trim($value), '{')) {
            $decoded = json_decode($value, true);
            if (is_array($decoded)) {
                return $decoded;
            }
        }
        return $value;
    }
}
