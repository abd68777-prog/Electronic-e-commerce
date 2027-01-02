<?php

use App\Enums\AuditKind;
use App\Enums\UserStatus;
use App\Enums\UserType;
use App\Models\AuditLog;
use App\Models\User;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;

/**
 * Runs an owner command and returns the password it printed (its last line).
 *
 * @param  array<string, string>  $arguments
 */
function printedPassword(string $command, array $arguments): string
{
    expect(Artisan::call($command, $arguments))->toBe(0);

    return str(Artisan::output())->trim()->afterLast("\n")->trim()->toString();
}

describe('owner:create', function () {
    it('adds another owner who signs in with the printed password and has every ability', function () {
        $first = User::factory()->owner()->create(['password' => 'first-secret-1']);
        $first->createToken('admin', ['admin']);

        $password = printedPassword('owner:create', ['email' => ' Second@Example.com ', '--name' => 'المالك الثاني']);

        $this->postJson(route('admin.auth.login'), ['email' => 'second@example.com', 'password' => $password])->assertOk();

        $second = User::query()->where('email', 'second@example.com')->sole();
        $this->withToken($second->createToken('admin', ['admin'])->plainTextToken)->getJson(route('admin.me'))
            ->assertOk()->assertJsonPath('data.name', 'المالك الثاني')->assertJsonCount(16, 'data.abilities');

        expect($second->type)->toBe(UserType::Owner)
            ->and($second->status)->toBe(UserStatus::Active)
            ->and(Hash::check('first-secret-1', $first->fresh()->password))->toBeTrue()
            ->and($first->tokens()->count())->toBe(1);
    });

    it('names the owner after the email when no name is given', function () {
        printedPassword('owner:create', ['email' => 'second@example.com']);

        expect(User::query()->where('email', 'second@example.com')->sole()->name)->toBe('second');
    });

    it('is audited as the system, without the password', function () {
        $password = printedPassword('owner:create', ['email' => 'second@example.com', '--name' => 'Second']);

        $log = AuditLog::query()->where('action', 'account.owner_created')->sole();

        expect($log->actor_id)->toBeNull()
            ->and($log->subject_id)->toBe(User::query()->where('email', 'second@example.com')->sole()->id)
            ->and($log->after)->toEqual(['name' => 'Second', 'email' => 'second@example.com'])
            ->and(json_encode($log->getAttributes()))->not->toContain($password)
            ->and(AuditKind::of($log->action))->toBe(AuditKind::Create);
    });

    it('refuses an email an account uses already and leaves that account as it is', function (string $type) {
        $existing = User::factory()->{$type}()->create(['email' => 'taken@example.com']);
        $before = $existing->fresh()->getAttributes();

        $this->artisan('owner:create', ['email' => 'Taken@example.com'])
            ->expectsOutputToContain('An account uses this email already.')->assertFailed();

        expect($existing->fresh()->getAttributes())->toBe($before)
            ->and(User::query()->count())->toBe(1)
            ->and(AuditLog::query()->count())->toBe(0);
    })->with(['customer', 'staff', 'owner']);

    it('refuses an invalid email', function () {
        $this->artisan('owner:create', ['email' => 'not-an-email'])->assertFailed();

        expect(User::query()->count())->toBe(0);
    });
});

describe('owner:reset-password with several owners', function () {
    beforeEach(function () {
        $this->first = User::factory()->owner()->create(['email' => 'first@example.com', 'password' => 'first-secret-1']);
        $this->second = User::factory()->owner()->create(['email' => 'second@example.com', 'password' => 'second-secret-1']);
    });

    it('asks which owner and changes nothing', function (array $arguments) {
        User::factory()->staff()->create(['email' => 'staff@example.com']);

        $this->artisan('owner:reset-password', $arguments)
            ->expectsOutputToContain('first@example.com, second@example.com')->assertFailed();

        expect(Hash::check('first-secret-1', $this->first->fresh()->password))->toBeTrue()
            ->and(Hash::check('second-secret-1', $this->second->fresh()->password))->toBeTrue()
            ->and(AuditLog::query()->count())->toBe(0);
    })->with([
        'no email' => [[]],
        'a staff email' => [['email' => 'staff@example.com']],
    ]);

    it('resets only the owner whose email is given', function () {
        $password = printedPassword('owner:reset-password', ['email' => 'Second@example.com']);

        expect(Hash::check($password, $this->second->fresh()->password))->toBeTrue()
            ->and(Hash::check('first-secret-1', $this->first->fresh()->password))->toBeTrue();
    });
});

describe('the panel', function () {
    beforeEach(function () {
        Mail::fake();
        $this->withToken(User::factory()->owner()->create()->createToken('admin', ['admin'])->plainTextToken);
    });

    it('never makes an owner from a staff invitation or its correction', function () {
        $this->postJson(route('admin.staff.store'), ['name' => 'سارة', 'email' => 'sara@example.com', 'type' => 'owner'])->assertCreated();
        $staff = User::query()->where('email', 'sara@example.com')->sole();
        expect($staff->type)->toBe(UserType::Staff);

        $this->patchJson(route('admin.staff.update', $staff->id), ['name' => 'سارة أحمد', 'type' => 'owner'])->assertOk();
        expect($staff->fresh()->type)->toBe(UserType::Staff);
    });

    it('does not let an owner disable another owner', function () {
        $other = User::factory()->owner()->create();

        $this->postJson(route('admin.staff.disable', $other->id))->assertUnprocessable();

        expect($other->fresh()->status)->toBe(UserStatus::Active);
    });
});
