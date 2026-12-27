<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\Review\PublishedReviewQuery;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

/** Avaliações que o profissional logado recebeu, para ele responder. */
class ReceivedReviewController extends Controller
{
    public function __invoke(Request $request, PublishedReviewQuery $reviews): AnonymousResourceCollection
    {
        return $reviews->paginate($request->user()->id, null, $request->boolean('unanswered'));
    }
}
