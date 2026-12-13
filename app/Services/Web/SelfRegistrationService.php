<?php

namespace App\Services\Web;

use App\Enums\OccupancyType;
use App\Models\Building;
use App\Models\Complex;
use App\Models\Role;
use App\Models\UnitInvitation;
use App\Models\User;
use App\Models\UserRoleAssignment;
use App\Services\UnitInvitationService;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

final class SelfRegistrationService
{
    public function __construct(
        private readonly UnitInvitationService $invitations
    ) {}

    public function assertRegistrationCanProceed(
        array $data
    ): void {
        $this->personaConfiguration(
            (string) ($data['persona'] ?? '')
        );

        $this->role(
            (string) $data['persona']
        );

        if (
            $this->personaKind($data)
                === 'resident'
        ) {
            $this->residentInvitation($data);
        }
    }

    /**
     * @return array{user: User, destination: string}
     */
    public function register(array $data): array
    {
        return DB::transaction(
            function () use ($data): array {
                $this->assertRegistrationCanProceed(
                    $data
                );

                $role = $this->role(
                    (string) $data['persona']
                );

                $kind = $this->personaKind(
                    $data
                );

                /*
                 * Residents invited by management already have a User record
                 * and a unit relationship. Claim and activate that account
                 * instead of creating a duplicate User.
                 */
                if ($kind === 'resident') {
                    $invitation = $this->residentInvitation(
                        $data
                    );

                    $user = User::query()
                        ->lockForUpdate()
                        ->findOrFail(
                            $invitation->invited_user_id
                        );

                    if ($user->is_blocked) {
                        throw ValidationException::withMessages([
                            'invitation_token' => [
                                'حساب کاربری شما مسدود است؛ برای فعال‌سازی با مدیر ساختمان تماس بگیرید.',
                            ],
                        ]);
                    }

                    $user->forceFill([
                        'password' => $data['password_hash'],
                        'mobile_verified_at' => now(),
                        'is_active' => true,
                    ])->save();

                    $invitation = $this->invitations
                        ->accept(
                            (string) $data[
                                'invitation_token'
                            ],
                            $user
                        );

                    $this->assignRole(
                        $user,
                        $role,
                        $invitation->unit
                    );

                    return [
                        'user' => $user->refresh(),
                        'destination' =>
                            'portal.resident.dashboard',
                        'created' => false,
                    ];
                }

                $this->assertIdentityIsAvailable(
                    $data
                );

                $user = User::query()->create([
                    'first_name' => $data['first_name'],
                    'last_name' => $data['last_name'],
                    'mobile' => $data['mobile'],
                    'email' => $data['email'] ?? null,
                    'mobile_verified_at' => now(),
                    'email_verified_at' => null,
                    'password' => $data['password_hash'],
                    'is_active' => true,
                    'is_blocked' => false,
                ]);

                if ($kind === 'management') {
                    $scope = $this->createWorkspace(
                        $data
                    );

                    $this->assignRole(
                        $user,
                        $role,
                        $scope
                    );

                    return [
                        'user' => $user,
                        'destination' => in_array($data['persona'], ['building_manager', 'block_manager', 'complex_manager'], true)
                            ? 'management.building-setup' : 'management.dashboard',
                        'destinationParameters' => [$scope instanceof Complex ? 'complex_id' : 'building_id' => $scope->getKey()],
                        'created' => true,
                    ];
                }

                $this->assignRole(
                    $user,
                    $role,
                    null
                );

                return [
                    'user' => $user,
                    'destination' =>
                        'portal.provider.dashboard',
                    'created' => true,
                ];
            },
            3
        );
    }

    public function personaForInvitation(
        string $rawToken
    ): string {
        $invitation = UnitInvitation::query()
            ->where(
                'token',
                hash('sha256', $rawToken)
            )
            ->first();

        if (
            ! $invitation
            || ! $invitation->isActive()
        ) {
            return 'tenant';
        }

        return $invitation->relation_type
            === OccupancyType::Owner
                ? 'owner'
                : 'tenant';
    }

    public function canAddStandalone(User $user): bool
    {
        return UserRoleAssignment::query()->active()
            ->where('user_id', $user->id)
            ->where('scope_type', (new Building)->getMorphClass())
            ->whereNull('ends_at')
            ->whereHas('role', fn ($query) => $query->where('name', 'building_manager'))
            ->whereIn('scope_id', Building::query()->select('id')->where('is_active', true))
            ->exists();
    }

    public function addStandalone(User $user, array $data): Building
    {
        return DB::transaction(function () use ($user, $data) {
            User::query()->lockForUpdate()->findOrFail($user->id);
            abort_unless($this->canAddStandalone($user), 403);
            $code = 'SET-B-'.substr(hash('sha256', $user->id.':'.$data['token']), 0, 36);
            $existing = Building::query()->where('code', $code)->first();
            if ($existing) {
                abort_unless(app(\App\Support\Authorization\PermissionChecker::class)->allows($user, 'blocks.create', $existing), 403);
                return $existing;
            }

            $building = $this->createWorkspace(['persona' => 'building_manager'] + $data, $code);
            $this->assignRole($user, $this->role('building_manager'), $building);

            return $building;
        }, 3);
    }

    private function createWorkspace(
        array $data,
        ?string $buildingCode = null
    ): Model {
        $complex = Complex::query()->create([
            'code' => $this->uniqueCode(
                Complex::class,
                'CMP'
            ),
            'title' => $data['persona'] === 'building_manager' ? $data['building_title'] : $data['complex_title'],
            'workspace_type' => match ($data['persona']) {
                'building_manager' => 'standalone',
                'block_manager' => 'unlinked',
                'complex_manager' => 'complex',
                default => null,
            },
            'province' => $data['province'],
            'city' => $data['city'],
            'address' => $data['address'] ?? null,
            'postal_code' => $data['postal_code'] ?? null,
            'sort_order' => 0,
            'is_active' => true,
        ]);

        // A complex manager adds the actual blocks during setup, not registration.
        if ($data['persona'] === 'complex_manager' && empty($data['building_title'])) {
            return $complex;
        }

        $building = Building::query()->create([
            'complex_id' => $complex->getKey(),
            'structure_type' => match ($data['persona']) {
                'building_manager' => 'standalone',
                'block_manager', 'complex_manager' => 'complex_block',
                default => null,
            },
            'code' => $buildingCode ?? $this->uniqueCode(
                Building::class,
                'BLD'
            ),
            'title' => $data['building_title'],
            'address' => $data['address'] ?? null,
            'postal_code' => $data['postal_code'] ?? null,
            'timezone' => 'Asia/Tehran',
            'currency' => 'IRR',
            'floors_count' => $data['floors_count'] ?? 0,
            'units_count' => $data['units_count'] ?? 0,
            'parking_count' => $data['parking_count'] ?? 0,
            'storage_count' => $data['storage_count'] ?? 0,
            'is_active' => true,
        ]);

        $scope = $this->personaConfiguration(
            (string) $data['persona']
        )['scope'] ?? 'building';

        return $scope === 'complex'
            ? $complex
            : $building;
    }

    private function residentInvitation(
        array $data
    ): UnitInvitation {
        try {
            $invitation = $this->invitations
                ->findForRegistrationCredential(
                    (string) (
                        $data[
                            'invitation_token'
                        ] ?? ''
                    )
                );
        } catch (ModelNotFoundException) {
            throw ValidationException::withMessages([
                'invitation_token' => [
                    'کد دعوت معتبر نیست یا دیگر در سامانه وجود ندارد.',
                ],
            ]);
        }

        $configuration =
            $this->personaConfiguration(
                (string) $data['persona']
            );

        $allowedTypes = $configuration[
            'invitation_types'
        ] ?? [];

        $relationType =
            $invitation->relation_type
                instanceof OccupancyType
                    ? $invitation
                        ->relation_type
                        ->value
                    : (string) $invitation
                        ->relation_type;

        if (
            ! in_array(
                $relationType,
                $allowedTypes,
                true
            )
        ) {
            throw ValidationException::withMessages([
                'persona' => [
                    'نوع حساب انتخاب‌شده با نوع ارتباط ثبت‌شده برای واحد مطابقت ندارد.',
                ],
            ]);
        }

        return $invitation;
    }

    private function assignRole(
        User $user,
        Role $role,
        ?Model $scope
    ): void {
        $query = UserRoleAssignment::query()
            ->where(
                'user_id',
                $user->getKey()
            )
            ->where(
                'role_id',
                $role->getKey()
            )
            ->where('is_active', true);

        if ($scope) {
            $query
                ->where(
                    'scope_type',
                    $scope->getMorphClass()
                )
                ->where(
                    'scope_id',
                    $scope->getKey()
                );
        } else {
            $query
                ->whereNull('scope_type')
                ->whereNull('scope_id');
        }

        if ($query->exists()) {
            return;
        }

        UserRoleAssignment::query()->create([
            'user_id' => $user->getKey(),
            'role_id' => $role->getKey(),
            'scope_type' => $scope?->getMorphClass(),
            'scope_id' => $scope?->getKey(),
            'starts_at' => now(),
            'ends_at' => null,
            'is_active' => true,
            'assigned_by' => $user->getKey(),
        ]);
    }

    private function assertIdentityIsAvailable(
        array $data
    ): void {
        if (
            User::query()
                ->where('mobile', $data['mobile'])
                ->exists()
        ) {
            throw ValidationException::withMessages([
                'mobile' => [
                    'این شماره موبایل قبلاً ثبت شده است؛ از صفحه ورود استفاده کنید.',
                ],
            ]);
        }

        if (
            filled($data['email'] ?? null)
            && User::query()
                ->where('email', $data['email'])
                ->exists()
        ) {
            throw ValidationException::withMessages([
                'email' => [
                    'این ایمیل قبلاً ثبت شده است.',
                ],
            ]);
        }
    }

    private function role(string $persona): Role
    {
        $role = Role::query()
            ->where('name', config("self_registration.personas.{$persona}.role", $persona))
            ->first();

        if (! $role) {
            throw ValidationException::withMessages([
                'persona' => [
                    'نقش انتخاب‌شده هنوز در سامانه فعال نشده است. لطفاً با پشتیبانی تماس بگیرید.',
                ],
            ]);
        }

        return $role;
    }

    private function personaKind(array $data): string
    {
        return (string) (
            $this->personaConfiguration(
                (string) ($data['persona'] ?? '')
            )['kind'] ?? ''
        );
    }

    private function personaConfiguration(
        string $persona
    ): array {
        $configuration = config(
            "self_registration.personas.{$persona}"
        );

        if (! is_array($configuration)) {
            throw ValidationException::withMessages([
                'persona' => [
                    'نوع حساب انتخاب‌شده قابل ثبت‌نام عمومی نیست.',
                ],
            ]);
        }

        return $configuration;
    }

    /**
     * @param  class-string<Model>  $model
     */
    private function uniqueCode(
        string $model,
        string $prefix
    ): string {
        do {
            $code = $prefix.'-'.Str::upper(
                Str::random(10)
            );
        } while (
            $model::query()
                ->where('code', $code)
                ->exists()
        );

        return $code;
    }
}
