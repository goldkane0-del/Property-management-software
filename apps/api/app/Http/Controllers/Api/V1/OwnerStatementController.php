<?php

namespace App\Http\Controllers\Api\V1;

use App\Models\Books;
use App\Support\Banking\OwnerStatements;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** What happened to the money held for each of an owner's properties in a period. */
final class OwnerStatementController
{
    public function __construct(private readonly OwnerStatements $statements) {}

    public function show(Request $request): JsonResponse
    {
        $data = $request->validate([
            'books_id' => ['required', 'uuid'], 'owner_id' => ['required', 'uuid'],
            'from' => ['required', 'date_format:Y-m-d'], 'to' => ['required', 'date_format:Y-m-d', 'after_or_equal:from'],
        ]);
        $books = Books::query()->findOrFail($data['books_id']);
        abort_unless($this->statements->table('owners')->where('id', $data['owner_id'])->exists(), 404);

        return response()->json(['data' => $this->statements->sections($books, $data['owner_id'], $data['from'], $data['to'])]);
    }
}
