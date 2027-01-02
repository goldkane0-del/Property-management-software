<?php

namespace App\Http\Controllers\Api\V1;

use App\Models\Document;
use App\Models\Lease;
use App\Support\Access\PeopleScope;
use App\Support\Access\Permissions;
use App\Support\Access\PropertyScope;
use App\Support\Audit\Audit;
use App\Support\Database\TenantContext;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use RuntimeException;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Throwable;

/**
 * Files stay in a private bucket and pass through the API, so every read and write is
 * permission-checked. Upload and download routes run outside the request transaction:
 * no database transaction is open while talking to storage.
 */
final class DocumentController
{
    public function __construct(
        private readonly TenantContext $context,
        private readonly PropertyScope $scope,
        private readonly PeopleScope $people,
        private readonly Audit $audit,
    ) {}

    public function index(Request $request): JsonResponse
    {
        $data = $request->validate([
            'search' => ['nullable', 'string', 'max:100'],
            'category' => ['nullable', Rule::in((array) config('documents.categories'))],
            'property_id' => ['nullable', 'uuid'],
            'owner_id' => ['nullable', 'uuid'],
            'tenant_id' => ['nullable', 'uuid'],
            'lease_id' => ['nullable', 'uuid'],
            'expiring' => ['nullable', 'boolean'],
        ]);
        $query = $this->visible($request)->whereNull('archived_at')->orderByDesc('created_at')->orderByDesc('id');
        if (! empty($data['category'])) {
            $query->where('category', $data['category']);
        }
        foreach (['property_id', 'owner_id', 'tenant_id', 'lease_id'] as $subject) {
            if (! empty($data[$subject])) {
                $query->where($subject, $data[$subject]);
            }
        }
        if ($request->boolean('expiring')) {
            // Already expired, or expiring within 30 days.
            $query->whereNotNull('expires_on')->where('expires_on', '<=', now()->addDays(30)->toDateString());
        }
        if (! empty($data['search'])) {
            $like = '%'.addcslashes($data['search'], '%_\\').'%';
            $query->where(fn (Builder $q) => $q->where('title', 'ilike', $like)->orWhereIn('id',
                DB::table('document_versions')->select('document_id')
                    ->where('organisation_id', $this->context->organisationId())->where('file_name', 'ilike', $like)));
        }

        $page = $query->paginate(25);
        $page->through(fn (Document $document) => $this->present($document));

        return response()->json($page);
    }

    public function show(Request $request, string $id): JsonResponse
    {
        $document = $this->visible($request)->findOrFail($id);

        return response()->json(['data' => $this->present($document) + ['versions' => $this->versions($document)
            ->join('users as u', 'u.id', '=', 'v.uploaded_by')->orderByDesc('v.number')
            ->get(['v.number', 'v.file_name', 'v.size', 'u.name as uploaded_by', 'v.created_at'])]]);
    }

    public function store(Request $request): JsonResponse
    {
        $organisation = (string) $request->header('X-Organisation-Id');
        $data = $this->context->run($organisation, fn () => $this->validatedUpload($request) + $this->validatedTarget($request));
        /** @var UploadedFile $file */
        $file = $data['file'];
        $documentId = (string) Str::uuid7();
        $stored = $this->put($organisation, $documentId, $file);

        return $this->recording($stored['storage_key'], $organisation, function () use ($request, $data, $documentId, $stored) {
            $document = new Document(collect($data)->only(['property_id', 'unit_id', 'owner_id', 'tenant_id', 'lease_id', 'category', 'title', 'expires_on'])->all());
            $document->id = $documentId;
            $document->save();
            $this->addVersion($request, $document, 1, $stored);
            $this->log($request, 'document.uploaded', $document, ['title' => $document->title]);

            return response()->json(['data' => $this->present($document)], 201);
        });
    }

    public function storeVersion(Request $request, string $id): JsonResponse
    {
        $organisation = (string) $request->header('X-Organisation-Id');
        $data = $this->context->run($organisation, function () use ($request, $id) {
            $this->visible($request)->whereNull('archived_at')->findOrFail($id);

            return $this->validatedUpload($request);
        });
        /** @var UploadedFile $file */
        $file = $data['file'];
        $stored = $this->put($organisation, $id, $file);

        return $this->recording($stored['storage_key'], $organisation, function () use ($request, $id, $stored) {
            // Locked so two uploads cannot take the same version number.
            $document = $this->visible($request)->whereNull('archived_at')->lockForUpdate()->findOrFail($id);
            $number = (int) $this->versions($document)->max('v.number') + 1;
            $this->addVersion($request, $document, $number, $stored);
            $this->log($request, 'document.version_added', $document, ['version' => $number]);

            return response()->json(['data' => $this->present($document)], 201);
        });
    }

    public function download(Request $request, string $id, int $number): StreamedResponse
    {
        $version = $this->context->run((string) $request->header('X-Organisation-Id'), function () use ($request, $id, $number) {
            $document = $this->visible($request)->findOrFail($id);
            $version = $this->versions($document)->where('v.number', $number)->first();
            abort_if($version === null, 404);
            $this->log($request, 'document.downloaded', $document, ['version' => $number]);

            return $version;
        });
        abort_unless(Storage::disk('s3')->exists($version->storage_key), 404);

        return Storage::disk('s3')->download($version->storage_key, $version->file_name, [
            'Content-Type' => $version->mime_type,
            'X-Content-Type-Options' => 'nosniff',
            'Cache-Control' => 'private, no-store',
        ]);
    }

    public function update(Request $request, string $id): JsonResponse
    {
        $document = $this->visible($request)->whereNull('archived_at')->findOrFail($id);
        $data = $request->validate($this->detailRules());
        $before = $document->only(array_keys($data));
        $document->update($data);
        $this->audit->record((string) $request->user()?->getAuthIdentifier(), 'document.updated', 'document', $document->id, $before, $data);

        return response()->json(['data' => $this->present($document->refresh())]);
    }

    /** Whether the tenant or owner it concerns can see it in their portal. */
    public function share(Request $request, string $id): JsonResponse
    {
        $document = $this->visible($request)->whereNull('archived_at')->findOrFail($id);
        $data = $request->validate(['shared' => ['required', 'boolean']]);
        $document->update($data);
        $this->audit->record((string) $request->user()?->getAuthIdentifier(), 'document.shared', 'document', $document->id, after: $data);

        return response()->json(null, 204);
    }

    /** Documents are kept: archiving hides them. */
    public function archive(Request $request, string $id): JsonResponse
    {
        $document = $this->visible($request)->whereNull('archived_at')->findOrFail($id);
        $document->update(['archived_at' => now()]);
        $this->log($request, 'document.archived', $document, ['title' => $document->title]);

        return response()->json(null, 204);
    }

    /**
     * Each document follows what it is about: a property, an owner or a tenant. Company
     * documents, about none of these, are only for those who see every property.
     *
     * @return Builder<Document>
     */
    private function visible(Request $request): Builder
    {
        $permissions = (array) $request->attributes->get('permissions');
        $everything = in_array(Permissions::PROPERTIES_ALL, $permissions, true);

        // A lease's papers carry its terms, so they need the right to see leases.
        $leases = in_array(Permissions::LEASES_VIEW, $permissions, true);

        return Document::query()->when(! $leases, fn (Builder $q) => $q->whereNull('lease_id'))->where(function (Builder $query) use ($request, $permissions, $everything) {
            $query->where(function (Builder $plain) use ($request, $everything) {
                $plain->whereNull('owner_id')->whereNull('tenant_id');
                if (! $everything) {
                    $plain->whereIn('property_id', $this->scope->properties($request)->select('properties.id'));
                }
            });
            if (in_array(Permissions::OWNERS_VIEW, $permissions, true)) {
                $query->orWhereIn('owner_id', $this->people->owners($request)->select('owners.id'));
            }
            if (in_array(Permissions::APPLICATIONS_VIEW, $permissions, true)) {
                $query->orWhereIn('tenant_id', $this->people->tenants($request)->select('tenants.id'));
            }
        });
    }

    private function versions(Document $document): \Illuminate\Database\Query\Builder
    {
        return DB::table('document_versions as v')
            ->where('v.organisation_id', $this->context->organisationId())->where('v.document_id', $document->id);
    }

    /** @return array<string, list<mixed>> */
    private function detailRules(): array
    {
        return [
            'title' => ['required', 'string', 'max:255'],
            'category' => ['required', Rule::in((array) config('documents.categories'))],
            'expires_on' => ['present', 'nullable', 'date_format:Y-m-d'],
        ];
    }

    /** @return array<string, mixed> */
    private function validatedUpload(Request $request): array
    {
        $extensions = implode(',', (array) config('documents.extensions'));

        return $request->validate(['file' => ['required', 'file', 'max:'.config('documents.max_kilobytes'),
            "extensions:{$extensions}", "mimes:{$extensions}"]]);
    }

    /** @return array<string, mixed> */
    private function validatedTarget(Request $request): array
    {
        $organisation = $this->context->organisationId();
        $data = $request->validate($this->detailRules() + [
            'property_id' => ['present', 'nullable', 'uuid'],
            'unit_id' => ['present', 'nullable', 'uuid'],
            'owner_id' => ['nullable', 'uuid'],
            'tenant_id' => ['nullable', 'uuid'],
            'lease_id' => ['nullable', 'uuid'],
        ]);
        $permissions = (array) $request->attributes->get('permissions');
        if (! empty($data['lease_id'])) {
            abort_unless(in_array(Permissions::LEASES_VIEW, $permissions, true), 403);
            // The lease decides the property, so the two can never disagree.
            $data['property_id'] = Lease::query()->findOrFail($data['lease_id'])->property_id;
            $data['unit_id'] = null;
        }
        $subjects = array_filter([$data['property_id'], $data['owner_id'] ?? null, $data['tenant_id'] ?? null]);
        abort_if(count($subjects) > 1, 422, 'A document is about one property, owner or tenant.');

        if ($data['property_id'] === null) {
            abort_if($data['unit_id'] !== null, 422, 'A unit needs its property.');
            if (! empty($data['owner_id'])) {
                abort_unless(in_array(Permissions::OWNERS_VIEW, $permissions, true), 403);
                $this->people->owners($request)->findOrFail($data['owner_id']);
            } elseif (! empty($data['tenant_id'])) {
                abort_unless(in_array(Permissions::APPLICATIONS_VIEW, $permissions, true), 403);
                $this->people->tenants($request)->findOrFail($data['tenant_id']);
            } else {
                abort_unless(in_array(Permissions::PROPERTIES_ALL, $permissions, true), 403);
            }
        } else {
            $this->scope->find($request, $data['property_id']);
            if ($data['unit_id'] !== null) {
                $request->validate(['unit_id' => [Rule::exists('units', 'id')
                    ->where('organisation_id', $organisation)->where('property_id', $data['property_id'])]]);
            }
        }

        return $data;
    }

    /** @return array{file_name: string, mime_type: string, size: int, sha256: string, storage_key: string} */
    private function put(string $organisation, string $documentId, UploadedFile $file): array
    {
        // The stored name is ours; the person's file name is only a label.
        $key = "organisations/{$organisation}/documents/{$documentId}/".Str::uuid7();
        $stream = fopen($file->getRealPath(), 'rb');
        if ($stream === false || ! Storage::disk('s3')->put($key, $stream)) {
            throw new RuntimeException('The file could not be stored.');
        }

        return [
            'file_name' => mb_substr(basename(str_replace('\\', '/', $file->getClientOriginalName())), -200),
            'mime_type' => (string) $file->getMimeType(),
            'size' => (int) $file->getSize(),
            'sha256' => (string) hash_file('sha256', $file->getRealPath()),
            'storage_key' => $key,
        ];
    }

    /**
     * Records a stored file, removing the file again if the record cannot be written.
     *
     * @param  \Closure(): JsonResponse  $write
     */
    private function recording(string $key, string $organisation, \Closure $write): JsonResponse
    {
        try {
            return $this->context->run($organisation, $write);
        } catch (Throwable $error) {
            Storage::disk('s3')->delete($key);
            throw $error;
        }
    }

    /** @param array<string, mixed> $stored */
    private function addVersion(Request $request, Document $document, int $number, array $stored): void
    {
        DB::table('document_versions')->insert($stored + [
            'id' => (string) Str::uuid7(),
            'organisation_id' => $this->context->organisationId(),
            'document_id' => $document->id,
            'number' => $number,
            'uploaded_by' => (string) $request->user()?->getAuthIdentifier(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    /** @return array<string, mixed> */
    private function present(Document $document): array
    {
        $latest = $this->versions($document)->orderByDesc('v.number')->first();

        return $document->only(['id', 'property_id', 'unit_id', 'owner_id', 'tenant_id', 'lease_id', 'category', 'title']) + [
            'expires_on' => $document->expires_on === null ? null : substr($document->expires_on, 0, 10),
            'version' => (int) ($latest->number ?? 0),
            'file_name' => (string) ($latest->file_name ?? ''),
            'mime_type' => (string) ($latest->mime_type ?? ''),
            'size' => (int) ($latest->size ?? 0),
            'shared' => (bool) $document->getAttribute('shared'),
        ];
    }

    /** @param array<string, mixed> $after */
    private function log(Request $request, string $action, Document $document, array $after): void
    {
        $this->audit->record((string) $request->user()?->getAuthIdentifier(), $action, 'document', $document->id, after: $after);
    }
}
