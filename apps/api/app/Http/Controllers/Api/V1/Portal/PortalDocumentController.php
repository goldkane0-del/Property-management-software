<?php

namespace App\Http\Controllers\Api\V1\Portal;

use App\Support\Audit\Audit;
use App\Support\Database\TenantContext;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Documents staff have shared: a tenant's own and their leases'; an owner's own and their
 * properties'. Nothing is visible until it is marked as shared.
 */
final class PortalDocumentController
{
    public function __construct(private readonly TenantContext $context, private readonly Audit $audit) {}

    public function index(Request $request): JsonResponse
    {
        return response()->json(['data' => $this->visible($request)->orderBy('title')->get(['id', 'title', 'category'])]);
    }

    /** The latest version. Storage is read with no transaction open. */
    public function download(Request $request, string $id): StreamedResponse
    {
        $organisation = (string) $request->header('X-Organisation-Id');
        $user = (string) $request->user()?->getAuthIdentifier();
        $version = $this->context->run($organisation, function () use ($request, $id, $user) {
            abort_unless($this->visible($request)->where('id', $id)->exists(), 404);
            $this->audit->record($user, 'document.downloaded', 'document', $id);

            return DB::table('document_versions')->where('organisation_id', $this->context->organisationId())
                ->where('document_id', $id)->orderByDesc('number')->first();
        }, userId: $user);
        abort_if($version === null || ! Storage::disk('s3')->exists($version->storage_key), 404);

        return Storage::disk('s3')->download($version->storage_key, $version->file_name, [
            'Content-Type' => $version->mime_type, 'X-Content-Type-Options' => 'nosniff', 'Cache-Control' => 'private, no-store',
        ]);
    }

    private function visible(Request $request): Builder
    {
        // /api/v1/portal/{tenant|owner}/documents
        $kind = $request->segment(4);
        $organisation = $this->context->organisationId();
        $ids = (array) $request->attributes->get('portal_ids');
        $table = fn (string $name) => DB::table($name)->where("{$name}.organisation_id", $organisation);
        $query = $table('documents')->where('shared', true)->whereNull('archived_at');

        if ($kind === 'tenant') {
            return $query->where(fn (Builder $q) => $q->whereIn('tenant_id', $ids)
                ->orWhereIn('lease_id', $table('lease_tenants')->select('lease_id')->whereIn('tenant_id', $ids)));
        }
        $today = now()->toDateString();
        $held = fn (string $name) => $table($name)->select('property_id')->whereIn('owner_id', $ids)
            ->where('starts_on', '<=', $today)->where(fn (Builder $q) => $q->whereNull('ends_on')->orWhere('ends_on', '>=', $today));

        return $query->where(fn (Builder $q) => $q->whereIn('owner_id', $ids)
            ->orWhere(fn (Builder $p) => $p->whereNull('lease_id')->whereNull('tenant_id')
                ->where(fn (Builder $either) => $either->whereIn('property_id', $held('ownerships'))
                    ->orWhereIn('property_id', $held('management_agreements')))));
    }
}
