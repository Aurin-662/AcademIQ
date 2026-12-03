<?php

namespace App\Services\Accounts;

use App\Enums\Role;
use App\Models\StudentProfile;
use App\Models\StudentReference;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

class StudentAccounts
{
    public static function rollRules(): array
    {
        return ['required', 'string', 'regex:/\A\d{'.config('academiq.student_roll_digits').'}\z/',
            Rule::unique('student_profiles', 'student_reference'), Rule::unique('student_references', 'student_reference')];
    }

    public static function departmentRules(): array
    {
        return ['required', 'integer', Rule::in(array_keys(config('academiq.programmes')))];
    }

    public static function messages(): array
    {
        return [
            'student_reference.regex' => 'The roll must be '.config('academiq.student_roll_digits').' digits, for example 2207096.',
            'student_reference.unique' => 'An account with this roll already exists.',
        ];
    }

    public static function departments(): array
    {
        $options = [];
        foreach (config('academiq.department_codes') as $code => $short) {
            $options[$code] = $short.' - '.config('academiq.programmes')[$code];
        }
        asort($options);

        return $options;
    }

    public static function kuetEmail(string $name, string $roll): ?string
    {
        $words = preg_split('/\s+/', trim($name)) ?: [];
        $last = (string) end($words);
        if (preg_match('/(?!\p{Latin})\p{L}/u', $last)) {
            return null;
        }
        $surname = preg_replace('/[^a-z]/', '', Str::lower(Str::ascii($last)));

        return $surname === '' ? null : $surname.$roll.'@'.config('academiq.student_email_domain');
    }

    public static function isStudentDomain(string $email): bool
    {
        return Str::endsWith(Str::lower($email), '@'.config('academiq.student_email_domain'));
    }

    public function create(array $data, bool $selfRegistered): User
    {
        return DB::connection('mongodb')->transaction(function () use ($data, $selfRegistered) {
            $user = new User(['name' => $data['name'], 'email' => Str::lower($data['email']), 'password' => $data['password']]);
            $user->role = Role::Student->value;
            $user->is_active = true;
            $user->must_change_password = ! $selfRegistered;
            $user->save();
            $this->attach($user, $data['student_reference'], (int) $data['department'], $selfRegistered);

            return $user;
        });
    }

    public function attach(User $user, string $roll, int $department, bool $selfRegistered = false): void
    {
        $id = (string) $user->getKey();
        StudentReference::create(['student_reference' => $roll, 'user_id' => $id, 'account_status' => 'active',
            'wallet_public_key' => null, 'self_registered' => $selfRegistered, 'confirmed_at' => $selfRegistered ? null : now()]);
        StudentProfile::create(['user_id' => $id, 'student_reference' => $roll, 'department' => config('academiq.programmes')[$department]]);
    }
}
