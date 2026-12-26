<?php

namespace App\Http\Controllers\Api\V1;

use App\Models\Team;
use App\Support\Audit\Audit;
use App\Support\Database\TenantContext;
use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

/** Teams group people. They grant no access; roles do that. */
final class TeamController
{
    public function __construct(private readonly TenantContext $context, private readonly Audit $audit) {}

    public function index(): JsonResponse
    {
        return response()->json(['data' => Team::query()->orderBy('name')->get()->map(fn (Team $team) => $this->present($team))]);
    }

    public function store(Request $request): JsonResponse
    {
        $data = $this->validated($request);
        $team = Team::create(['name' => $data['name']]);
        $this->setMembers($team, $data['member_ids']);
        $this->log($request, 'team.created', $team, null, $data);

        return response()->json(['data' => $this->present($team)], 201);
    }

    public function update(Request $request, string $id): JsonResponse
    {
        $team = Team::query()->lockForUpdate()->findOrFail($id);
        $before = ['name' => $team->name, 'member_ids' => $this->present($team)['member_ids']];
        $data = $this->validated($request, $team->id);
        $team->update(['name' => $data['name']]);
        $this->setMembers($team, $data['member_ids']);
        $this->log($request, 'team.updated', $team, $before, $data);

        return response()->json(['data' => $this->present($team)]);
    }

    public function destroy(Request $request, string $id): JsonResponse
    {
        $team = Team::query()->lockForUpdate()->findOrFail($id);
        $this->setMembers($team, []);
        $team->delete();
        $this->log($request, 'team.deleted', $team, ['name' => $team->name], null);

        return response()->json(null, 204);
    }

    /** @param list<string> $members */
    private function setMembers(Team $team, array $members): void
    {
        $organisation = $this->context->organisationId();
        DB::table('team_members')->where('organisation_id', $organisation)->where('team_id', $team->id)->delete();

        foreach ($members as $member) {
            DB::table('team_members')->insert([
                'id' => (string) Str::uuid7(), 'organisation_id' => $organisation,
                'team_id' => $team->id, 'membership_id' => $member,
                'created_at' => now(), 'updated_at' => now(),
            ]);
        }
    }

    /** @return array{name: string, member_ids: list<string>} */
    private function validated(Request $request, ?string $ignore = null): array
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:100', function (string $attribute, mixed $value, Closure $fail) use ($ignore) {
                $taken = Team::query()->whereRaw('lower(name) = ?', [mb_strtolower((string) $value)])
                    ->when($ignore, fn ($query) => $query->where('id', '!=', $ignore))->exists();
                if ($taken) {
                    $fail('A team with this name already exists.');
                }
            }],
            'member_ids' => ['present', 'array'],
            'member_ids.*' => ['bail', 'uuid', 'distinct',
                Rule::exists('memberships', 'id')->where('organisation_id', $this->context->organisationId())],
        ]);

        return ['name' => $data['name'], 'member_ids' => array_values($data['member_ids'])];
    }

    /** @return array{id: string, name: string, member_ids: list<string>} */
    private function present(Team $team): array
    {
        /** @var list<string> $members */
        $members = DB::table('team_members')
            ->where('organisation_id', $this->context->organisationId())->where('team_id', $team->id)
            ->orderBy('membership_id')->pluck('membership_id')->all();

        return ['id' => $team->id, 'name' => $team->name, 'member_ids' => $members];
    }

    /**
     * @param  array<string, mixed>|null  $before
     * @param  array<string, mixed>|null  $after
     */
    private function log(Request $request, string $action, Team $team, ?array $before, ?array $after): void
    {
        $this->audit->record((string) $request->user()?->getAuthIdentifier(), $action, 'team', $team->id, $before, $after);
    }
}
