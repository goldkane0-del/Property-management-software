<?php

namespace App\Http\Controllers\Api\V1;

use App\Models\Photo;
use App\Models\Property;
use App\Support\Access\PropertyScope;
use App\Support\Audit\Audit;
use App\Support\Database\TenantContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use RuntimeException;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Throwable;

/** Property and unit photographs. As with documents, storage is used outside any transaction. */
final class PhotoController
{
    public function __construct(
        private readonly TenantContext $context,
        private readonly PropertyScope $scope,
        private readonly Audit $audit,
    ) {}

    public function index(Request $request, string $propertyId): JsonResponse
    {
        $property = $this->scope->find($request, $propertyId);

        return response()->json(['data' => Photo::query()->where('property_id', $property->id)
            ->orderBy('created_at')->orderBy('id')->get(['id', 'unit_id', 'caption'])]);
    }

    public function store(Request $request, string $propertyId): JsonResponse
    {
        $organisation = (string) $request->header('X-Organisation-Id');
        $data = $this->context->run($organisation, function () use ($request, $propertyId, $organisation) {
            $this->open($request, $propertyId);

            return $request->validate([
                'file' => ['required', 'file', 'max:'.config('documents.max_kilobytes'),
                    'extensions:jpg,jpeg,png,webp', 'mimes:jpg,jpeg,png,webp'],
                'caption' => ['nullable', 'string', 'max:255'],
                'unit_id' => ['bail', 'nullable', 'uuid', Rule::exists('units', 'id')
                    ->where('organisation_id', $organisation)->where('property_id', $propertyId)],
            ]);
        });
        /** @var UploadedFile $file */
        $file = $data['file'];
        $key = "organisations/{$organisation}/photos/".Str::uuid7();
        $stream = fopen($file->getRealPath(), 'rb');
        if ($stream === false || ! Storage::disk('s3')->put($key, $stream)) {
            throw new RuntimeException('The photo could not be stored.');
        }

        try {
            return $this->context->run($organisation, function () use ($request, $propertyId, $data, $file, $key) {
                $photo = Photo::create([
                    'property_id' => $this->open($request, $propertyId)->id,
                    'unit_id' => $data['unit_id'] ?? null,
                    'caption' => $data['caption'] ?? null,
                    'mime_type' => (string) $file->getMimeType(),
                    'storage_key' => $key,
                ]);
                $this->log($request, 'photo.added', $photo->property_id);

                return response()->json(['data' => $photo->only(['id', 'unit_id', 'caption'])], 201);
            });
        } catch (Throwable $error) {
            Storage::disk('s3')->delete($key);
            throw $error;
        }
    }

    public function show(Request $request, string $id): StreamedResponse
    {
        $photo = $this->context->run((string) $request->header('X-Organisation-Id'), function () use ($request, $id) {
            $photo = Photo::query()->findOrFail($id);
            $this->scope->find($request, $photo->property_id);

            return $photo;
        });
        abort_unless(Storage::disk('s3')->exists($photo->storage_key), 404);

        return Storage::disk('s3')->response($photo->storage_key, null, [
            'Content-Type' => $photo->mime_type,
            'X-Content-Type-Options' => 'nosniff',
            'Cache-Control' => 'private, max-age=3600',
        ]);
    }

    public function destroy(Request $request, string $id): JsonResponse
    {
        $organisation = (string) $request->header('X-Organisation-Id');
        $key = $this->context->run($organisation, function () use ($request, $id) {
            $photo = Photo::query()->findOrFail($id);
            $this->open($request, $photo->property_id);
            $photo->delete();
            $this->log($request, 'photo.deleted', $photo->property_id);

            return $photo->storage_key;
        });
        // After the record is gone, so a failure here leaves an unused file, never a broken photo.
        Storage::disk('s3')->delete($key);

        return response()->json(null, 204);
    }

    private function open(Request $request, string $propertyId): Property
    {
        $property = $this->scope->find($request, $propertyId);
        abort_if($property->archived_at !== null, 409, 'Restore this property before changing it.');

        return $property;
    }

    private function log(Request $request, string $action, string $propertyId): void
    {
        $this->audit->record((string) $request->user()?->getAuthIdentifier(), $action, 'property', $propertyId);
    }
}
