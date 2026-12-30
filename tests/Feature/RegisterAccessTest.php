<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Support\Facades\Schema;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class RegisterAccessTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        // Only the tables this needs: the full migrations are written for MySQL
        $this->assertSame(':memory:', config('database.connections.sqlite.database'));
        $this->assertSame('sqlite', config('database.default'));
        Schema::create('users', function ($t) {
            $t->id();
            foreach (['username', 'name', 'email', 'phone_number', 'password', 'plain_password', 'role'] as $c) {
                $t->string($c)->nullable();
            }
            $t->timestamps();
        });
        Schema::create('personal_access_tokens', function ($t) {
            $t->id();
            $t->morphs('tokenable');
            $t->string('name');
            $t->string('token', 64);
            $t->text('abilities')->nullable();
            $t->timestamp('last_used_at')->nullable();
            $t->timestamp('expires_at')->nullable();
            $t->timestamps();
        });
    }

    private function payload(): array
    {
        return [
            'username' => 'newuser', 'name' => 'New User', 'email' => 'new@example.com', 'phone_number' => '9000000000',
            'password' => 'secret-123', 'password_confirmation' => 'secret-123', 'role' => 'user',
        ];
    }

    public function test_guest_cannot_register(): void
    {
        $this->postJson('/api/register', $this->payload())->assertUnauthorized();
        $this->assertSame(0, User::count());
    }

    public function test_other_roles_cannot_register(): void
    {
        foreach (['admin', 'receptionist', 'user'] as $role) {
            Sanctum::actingAs(new User(['role' => $role]));
            $this->postJson('/api/register', $this->payload())->assertForbidden();
        }
        $this->assertSame(0, User::count());
    }

    public function test_superadmin_can_register(): void
    {
        Sanctum::actingAs(new User(['role' => 'superadmin']));
        $this->postJson('/api/register', $this->payload())->assertCreated();
        $this->assertSame(1, User::count());
    }

    private const LOCKED = [
        ['GET', '/api/users'], ['PUT', '/api/users/1'], ['DELETE', '/api/users/1'],
        ['GET', '/api/database/export'], ['GET', '/api/database/download'],
    ];

    public function test_users_and_database_download_are_superadmin_only(): void
    {
        User::create(['username' => 'desk', 'name' => 'Desk', 'password' => 'secret-123', 'role' => 'user']);

        foreach (self::LOCKED as [$method, $url]) {
            $this->json($method, $url)->assertUnauthorized();
        }
        foreach (['admin', 'receptionist', 'user'] as $role) {
            Sanctum::actingAs(new User(['role' => $role]));
            foreach (self::LOCKED as [$method, $url]) {
                $this->json($method, $url, ['role' => 'superadmin'])->assertForbidden();
            }
        }
        $this->assertSame('user', User::find(1)->role);
    }

    public function test_superadmin_can_manage_users(): void
    {
        User::create(['username' => 'desk', 'name' => 'Desk', 'password' => 'secret-123', 'role' => 'user']);

        foreach (['superadmin', 'SUPER_ADMIN'] as $role) {
            Sanctum::actingAs(new User(['role' => $role]));
            $this->getJson('/api/users')->assertOk()->assertJsonCount(1);
        }
        $this->putJson('/api/users/1', ['role' => 'receptionist'])->assertOk();
        $this->assertSame('receptionist', User::find(1)->role);
        $this->deleteJson('/api/users/1')->assertOk();
        $this->assertSame(0, User::count());
    }

    public function test_dangerous_routes_are_gone(): void
    {
        $this->getJson('/api/cleanup-test-records')->assertNotFound();
        $this->getJson('/api/run-migrations')->assertNotFound();
    }
}
