<?php

namespace App\Http\Controllers\Api\V1;

use App\Support\Access\Permissions;
use App\Support\Audit\Audit;
use App\Support\Database\TenantContext;
use App\Support\Maintenance\Work;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use RuntimeException;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Throwable;

/**
 * Before and after photographs, inspection photographs and contractor documents. Storage is
 * used outside any transaction. A file is seen by whoever can see the record it belongs to.
 */
final class MaintenanceFileController
{
    private const SUBJECTS = ['vendors' => 'vendor_id', 'work-orders' => 'work_order_id', 'inspections' => 'inspection_id'];

    public function __construct(private readonly TenantContext $context, private readonly Work $work, private readonly Audit $audit) {}

    public function index(Request $request, string $subject, string $id): JsonResponse
    {
        $this->subject($request, $subject, $id);

        return response()->json(['data' => $this->work->table('maintenance_files')->where(self::SUBJECTS[$subject], $id)
            ->orderBy('created_at')->orderBy('id')->get(['id', 'kind', 'name'])]);
    }

    public function store(Request $request, string $subject, string $id): JsonResponse
    {
        $organisation = (string) $request->header('X-Organisation-Id');
        $user = (string) $request->user()?->getAuthIdentifier();
        $data = $this->context->run($organisation, function () use ($request, $subject, $id) {
            $this->writable($request, $subject, $id);

            return $request->validate([
                'file' => ['required', 'file', 'max:'.config('documents.max_kilobytes'),
                    'extensions:jpg,jpeg,png,webp,pdf', 'mimes:jpg,jpeg,png,webp,pdf'],
                'kind' => ['required', Rule::in(['before', 'after', 'photo', 'document'])],
            ]);
        }, userId: $user);
        /** @var UploadedFile $file */
        $file = $data['file'];
        $key = "organisations/{$organisation}/maintenance/".Str::uuid7();
        $stream = fopen($file->getRealPath(), 'rb');
        if ($stream === false || ! Storage::disk('s3')->put($key, $stream)) {
            throw new RuntimeException('The file could not be stored.');
        }

        try {
            $created = $this->context->run($organisation, function () use ($request, $subject, $id, $data, $file, $key, $user) {
                $this->writable($request, $subject, $id);
                $created = $this->work->insert('maintenance_files', [self::SUBJECTS[$subject] => $id, 'kind' => $data['kind'],
                    'name' => mb_substr(basename($file->getClientOriginalName()), 0, 200),
                    'mime_type' => (string) $file->getMimeType(), 'storage_key' => $key]);
                $this->audit->record($user, 'maintenance_file.added', 'maintenance_file', $created);

                return $created;
            }, userId: $user);
        } catch (Throwable $error) {
            Storage::disk('s3')->delete($key);
            throw $error;
        }

        return response()->json(['data' => ['id' => $created]], 201);
    }

    public function show(Request $request, string $id): StreamedResponse
    {
        $file = $this->context->run((string) $request->header('X-Organisation-Id'), function () use ($request, $id) {
            $file = $this->work->table('maintenance_files')->where('id', $id)->first();
            abort_if($file === null, 404);
            foreach (self::SUBJECTS as $subject => $column) {
                if ($file->{$column} !== null) {
                    $this->subject($request, $subject, (string) $file->{$column});
                }
            }

            return $file;
        }, userId: (string) $request->user()?->getAuthIdentifier());
        abort_unless(Storage::disk('s3')->exists($file->storage_key), 404);

        return Storage::disk('s3')->download($file->storage_key, $file->name, [
            'Content-Type' => $file->mime_type, 'X-Content-Type-Options' => 'nosniff', 'Cache-Control' => 'private, max-age=3600',
        ]);
    }

    private function subject(Request $request, string $subject, string $id): ?\stdClass
    {
        abort_unless(isset(self::SUBJECTS[$subject]), 404);
        if ($subject === 'vendors') {
            abort_unless($this->work->can($request, Permissions::MAINTENANCE_VIEW), 403);
            abort_unless($this->work->table('vendors')->where('id', $id)->exists(), 404);

            return null;
        }
        abort_unless($this->work->can($request, $subject === 'inspections' ? Permissions::INSPECTIONS_VIEW : Permissions::MAINTENANCE_VIEW), 403);

        return $this->work->find($request, $subject === 'inspections' ? 'inspections' : 'work_orders', $id, assignable: true);
    }

    private function writable(Request $request, string $subject, string $id): void
    {
        $row = $this->subject($request, $subject, $id);
        $manage = $subject === 'inspections' ? Permissions::INSPECTIONS_MANAGE : Permissions::MAINTENANCE_MANAGE;
        if ($row === null) {
            abort_unless($this->work->can($request, $manage), 403);
        } else {
            $this->work->mayWorkOn($request, $row, $manage);
        }
    }
}
