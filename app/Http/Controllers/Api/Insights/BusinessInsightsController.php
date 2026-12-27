<?php

namespace App\Http\Controllers\Api\Insights;

use App\Enums\BusinessInsightRange;
use App\Http\Controllers\Controller;
use App\Services\Insights\Business\BusinessInsightsService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class BusinessInsightsController extends Controller
{
    public function __invoke(Request $request, BusinessInsightsService $insights): JsonResponse
    {
        $validated = $request->validate(['range' => ['sometimes', Rule::enum(BusinessInsightRange::class)]]);
        $range = BusinessInsightRange::from($validated['range'] ?? BusinessInsightRange::LAST_6_MONTHS->value);

        return response()->json(['data' => $insights->build($request->user(), $range)]);
    }
}
