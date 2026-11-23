<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Flight;
use App\Models\Hotel;
use App\Models\Package;
use App\Models\Review;
use App\Services\AuditService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class ReviewController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'target_type' => 'required|in:flight,hotel,package',
            'target_id' => 'required|integer',
        ]);

        $reviews = Review::with('user:id,name,role')
            ->where('target_type', $validated['target_type'])
            ->where('target_id', $validated['target_id'])
            ->latest()
            ->get();

        $avgRating = $reviews->avg('rating');
        $total = $reviews->count();

        return response()->json([
            'data' => [
                'reviews' => $reviews,
                'average_rating' => $avgRating ? round($avgRating, 1) : null,
                'total_reviews' => $total,
            ],
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'target_type' => 'required|in:flight,hotel,package',
            'target_id' => 'required|integer',
            'rating' => 'required|integer|between:1,5',
            'comment' => 'required|string|min:3|max:1000',
        ]);

        // Validate target existence
        match ($validated['target_type']) {
            'hotel' => Hotel::findOrFail($validated['target_id']),
            'flight' => Flight::findOrFail($validated['target_id']),
            'package' => Package::findOrFail($validated['target_id']),
        };

        $user = $request->user();

        $review = Review::updateOrCreate(
            [
                'user_id' => $user->id,
                'target_type' => $validated['target_type'],
                'target_id' => $validated['target_id'],
            ],
            [
                'rating' => $validated['rating'],
                'comment' => $validated['comment'],
            ]
        );

        AuditService::record($user->id, 'review.submitted', 'reviews', $review->id, [
            'target_type' => $validated['target_type'],
            'target_id' => $validated['target_id'],
            'rating' => $validated['rating'],
        ]);

        return response()->json([
            'message' => 'Review submitted successfully.',
            'data' => $review->load('user:id,name,role'),
        ], 201);
    }

    public function destroy(Request $request, Review $review): JsonResponse
    {
        $user = $request->user();
        if ($user->role !== 'admin' && $user->id !== $review->user_id) {
            abort(403, 'Unauthorized to delete this review.');
        }

        $review->delete();

        AuditService::record($user->id, 'review.deleted', 'reviews', $review->id);

        return response()->json(['message' => 'Review removed successfully.']);
    }
}
