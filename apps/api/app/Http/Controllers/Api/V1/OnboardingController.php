<?php

namespace App\Http\Controllers\Api\V1;

use App\Models\Branch;
use App\Models\LegalEntity;
use App\Models\Organisation;
use App\Support\Audit\Audit;
use App\Support\Database\TenantContext;
use App\Support\Money\Currency;
use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use InvalidArgumentException;

/** The first setup of a new company. Either part may be left for later. */
final class OnboardingController
{
    public function __invoke(Request $request, TenantContext $context, Audit $audit): JsonResponse
    {
        $organisation = Organisation::query()->lockForUpdate()->findOrFail($context->organisationId());
        abort_if($organisation->onboarded_at !== null, 409, 'Setup has already been completed.');

        $data = $request->validate([
            'legal_entity' => ['present', 'nullable', 'array'],
            'legal_entity.name' => ['required_with:legal_entity', 'string', 'max:255',
                Rule::unique('legal_entities', 'name')->where('organisation_id', $organisation->id)],
            'legal_entity.country' => ['required_with:legal_entity', 'string', 'regex:/^[A-Z]{2}$/'],
            'legal_entity.base_currency' => ['required_with:legal_entity', 'string', function (string $attribute, mixed $value, Closure $fail) {
                try {
                    Currency::of((string) $value);
                } catch (InvalidArgumentException) {
                    $fail('This is not a supported currency code.');
                }
            }],
            'branch_name' => ['present', 'nullable', 'string', 'max:255',
                Rule::unique('branches', 'name')->where('organisation_id', $organisation->id)],
        ]);
        $user = (string) $request->user()?->getAuthIdentifier();

        if ($data['legal_entity'] !== null) {
            $fields = [
                'name' => $data['legal_entity']['name'],
                'country' => $data['legal_entity']['country'],
                'base_currency' => $data['legal_entity']['base_currency'],
            ];
            $entity = LegalEntity::create($fields);
            $audit->record($user, 'legal_entity.created', 'legal_entity', $entity->id, after: $fields);
        }

        if ($data['branch_name'] !== null) {
            $branch = Branch::create(['name' => $data['branch_name']]);
            $audit->record($user, 'branch.created', 'branch', $branch->id, after: ['name' => $branch->name]);
        }

        $organisation->forceFill(['onboarded_at' => now()])->save();
        $audit->record($user, 'organisation.onboarded', 'organisation', $organisation->id);

        return response()->json(null, 204);
    }
}
