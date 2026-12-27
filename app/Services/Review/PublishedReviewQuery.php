<?php

namespace App\Services\Review;

use App\Http\Resources\PublicReviewResource;
use App\Models\Review;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

/**
 * Avaliações já aprovadas de um profissional, com a média e a distribuição no `meta`. Mesma
 * lista para a página pública e para o próprio profissional responder.
 */
final class PublishedReviewQuery
{
    private const PER_PAGE = 10;

    public function __construct(private readonly RatingAggregationService $ratings) {}

    public function paginate(int $professionalId, ?int $viewerId, bool $onlyUnanswered = false): AnonymousResourceCollection
    {
        $reviews = $this->published($professionalId)
            ->with(['client:id,name', 'response'])
            ->when($viewerId, fn (Builder $query) => $query->with([
                'helpfulVotes' => fn ($votes) => $votes->where('user_id', $viewerId),
            ]))
            ->when($onlyUnanswered, fn (Builder $query) => $query->whereDoesntHave('response'))
            // `id` desempata: sem ele, avaliação do mesmo segundo repete ou some entre páginas.
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->paginate(self::PER_PAGE);

        return PublicReviewResource::collection($reviews)->additional(['meta' => [
            'average_rating' => round($this->ratings->getAverageRating($professionalId), 2),
            'total_reviews' => $this->ratings->getTotalReviews($professionalId),
            'unanswered' => $this->published($professionalId)->whereDoesntHave('response')->count(),
            'distribution' => $this->ratings->getRatingDistribution($professionalId),
        ]]);
    }

    private function published(int $professionalId): Builder
    {
        return Review::query()->where('professional_id', $professionalId)->where('is_visible', true);
    }
}
