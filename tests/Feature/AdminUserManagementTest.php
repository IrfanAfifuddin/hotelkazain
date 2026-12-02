<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class AdminUserManagementTest extends TestCase
{
    use RefreshDatabase;

    public function test_validation_errors_are_shown_inside_the_user_modal(): void
    {
        $admin = User::factory()->create(['role' => 'Admin']);

        $page = $this->actingAs($admin)
            ->from(route('admin.users.index'))
            ->followingRedirects()
            ->post(route('admin.users.store'), [
                'user_name' => 'Resepsionis Baru',
                'username' => 'resepsionis_baru',
                'password' => '123',
            ]);

        $page->assertOk();
        $page->assertSee('id="inputPasswordError"', false);
        $page->assertSee('The password field must be at least 6 characters.');
        $page->assertSee('value="Resepsionis Baru"', false);
        $page->assertSee('value="resepsionis_baru"', false);
        $page->assertDontSee('id="userModal" class="fixed inset-0 z-50 hidden', false);
    }

    public function test_duplicate_username_validation_is_shown_inside_the_user_modal(): void
    {
        $admin = User::factory()->create(['role' => 'Admin']);

        User::factory()->create([
            'user_name' => 'Resepsionis Lama',
            'username' => 'resepsionis_baru',
            'role' => 'Receptionist',
        ]);

        $page = $this->actingAs($admin)
            ->from(route('admin.users.index'))
            ->followingRedirects()
            ->post(route('admin.users.store'), [
                'user_name' => 'Resepsionis Baru',
                'username' => 'resepsionis_baru',
                'password' => 'password123',
            ]);

        $page->assertOk();
        $page->assertSee('id="inputUsernameError"', false);
        $page->assertSee('The username has already been taken.');
        $page->assertDontSee('id="userModal" class="fixed inset-0 z-50 hidden', false);
    }
}
