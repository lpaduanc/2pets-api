<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Avaliação publicada. Do autor sai só o primeiro nome e a inicial do sobrenome: a página é
 * aberta a qualquer visitante e o tutor não escolheu publicar o nome completo.
 *
 * Exige `client`, `response` e, para saber se o visitante votou, `helpfulVotes`.
 */
class PublicReviewResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'user_name' => $this->authorName(),
            'rating' => $this->rating,
            'comment' => $this->comment,
            'is_verified' => $this->is_verified,
            'helpful_count' => (int) $this->helpful_count,
            'user_found_helpful' => $this->relationLoaded('helpfulVotes') && $this->helpfulVotes->isNotEmpty(),
            'created_at' => $this->created_at?->toIso8601String(),
            'response' => $this->response === null ? null : [
                'text' => $this->response->response,
                'created_at' => $this->response->created_at?->toIso8601String(),
            ],
        ];
    }

    private function authorName(): ?string
    {
        $parts = preg_split('/\s+/', trim((string) $this->client?->name), -1, PREG_SPLIT_NO_EMPTY);

        if ($parts === []) {
            return null;
        }

        if (count($parts) === 1) {
            return $parts[0];
        }

        return $parts[0].' '.mb_strtoupper(mb_substr(end($parts), 0, 1)).'.';
    }
}
