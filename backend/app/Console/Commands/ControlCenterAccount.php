<?php

namespace App\Console\Commands;

use App\Models\User;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Validator;

class ControlCenterAccount extends Command
{
    protected $signature = 'control-center:account {email?} {--rotate} {--password-stdin} {--generate-if-empty}';

    protected $description = 'Create a panel account or rotate its password and revoke old sessions';

    public function handle(): int
    {
        $generated = $this->option('generate-if-empty');
        if ($generated && User::query()->where('role', 'admin')->exists()) {
            $this->info('Existing administrator detected; credentials were preserved. No new account was created.');

            return self::SUCCESS;
        }

        $email = $generated
            ? 'admin-'.bin2hex(random_bytes(8)).'@example.invalid'
            : $this->argument('email');
        $password = $generated
            ? bin2hex(random_bytes(24))
            : ($this->option('password-stdin')
                ? rtrim((string) fgets(STDIN), "\r\n")
                : $this->secret('Password (16–72 bytes)'));
        if (! is_string($password) || strlen($password) < 16 || strlen($password) > 72
            || Validator::make(['email' => $email], ['email' => 'required|email|max:255'])->fails()) {
            $this->error('Supply a valid email address and a password of 16–72 bytes.');

            return self::FAILURE;
        }
        if (! $this->option('password-stdin') && $password !== $this->secret('Confirm password')) {
            $this->error('Passwords differ.');

            return self::FAILURE;
        }

        $saved = DB::transaction(function () use ($email, $password, $generated) {
            if ($generated && User::query()->where('role', 'admin')->lockForUpdate()->exists()) {
                return false;
            }
            $user = User::where('email', $email)->lockForUpdate()->first();
            if ($user && ! $this->option('rotate')) {
                return false;
            }
            $user ??= new User(['name' => 'Администратор', 'email' => $email, 'role' => 'admin']);
            $user->password = Hash::make($password);
            $user->save();
            $user->tokens()->delete();
            DB::table('sessions')->where('user_id', $user->id)->delete();

            return true;
        });

        if (! $saved) {
            $this->error('Account exists. Use --rotate to replace its credentials.');

            return self::FAILURE;
        }
        if ($generated) {
            $this->newLine();
            $this->info('Создана первая учётная запись администратора. Сохраните данные сейчас:');
            $this->line("Логин: {$email}");
            $this->line("Пароль: {$password}");
            $this->warn('Пароль показывается только один раз и не сохраняется в файлах конфигурации.');
        } else {
            $this->info('Account saved and previous credentials revoked.');
        }

        return self::SUCCESS;
    }
}
