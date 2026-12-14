<?php

namespace App\Services\Web;

use App\Models\User;
use App\Support\Input\DigitNormalizer;
use Illuminate\Validation\ValidationException;

final class MobileAccount
{
    public function __construct(private readonly DigitNormalizer $digits) {}

    public function normalize(string $value): string
    {
        $value = preg_replace('/[\s()\-]+/u', '', $this->digits->normalize($value));

        return preg_replace('/^(?:\+98|0098|98)?(9[0-9]{9})$/D', '0$1', $value);
    }

    public function find(string $mobile, string $field = 'mobile'): ?User
    {
        $mobile = $this->normalize($mobile);
        if (! preg_match('/^09[0-9]{9}$/D', $mobile)) {
            return null;
        }
        $national = substr($mobile, 1);
        $users = User::withTrashed()->whereIn('mobile', [
            $mobile, $national, '+98'.$national, '0098'.$national, '98'.$national,
        ])->limit(2)->get();
        if ($users->count() > 1) {
            throw ValidationException::withMessages([$field => 'برای این شماره چند حساب وجود دارد. موضوع را با پشتیبانی بررسی کنید.']);
        }

        return $users->first();
    }

    public function matches(User $user, array $identity): bool
    {
        return ! $user->trashed() && $user->is_active && ! $user->is_blocked
            && $user->first_name === $identity['first_name']
            && ($user->last_name ?? '') === ($identity['last_name'] ?? '');
    }
}
