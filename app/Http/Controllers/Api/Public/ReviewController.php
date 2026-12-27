<?php

namespace App\Http\Controllers\Api\Public;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Services\Review\PublishedReviewQuery;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

/**
 * Avaliações na página pública, sem login. `reviews/professional/{id}` exige sessão, e o
 * visitante que recebia o link via a página sem nenhuma avaliação.
 */
class ReviewController extends Controller
{
    public function __invoke(int $id, PublishedReviewQuery $reviews): AnonymousResourceCollection
    {
        abort_unless(User::whereKey($id)->visibleProfessional()->exists(), 404);

        return $reviews->paginate($id, auth('sanctum')->id());
    }
}
