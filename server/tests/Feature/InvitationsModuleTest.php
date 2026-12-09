<?php

namespace Tests\Feature;

use App\Enums\Module;
use App\Models\Corporation;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Slice 1 of docs/invitations-plan.md: the Invitations module is a feature
 * flag per firm, enforced by the API and advertised through /api/user.
 */
class InvitationsModuleTest extends TestCase
{
    use RefreshDatabase;

    private function switchedOn(User $user): User
    {
        $user->corporation->modules()->create(['module' => Module::Invitations]);

        return $user;
    }

    public function test_a_firm_without_the_module_gets_a_404()
    {
        $user = User::factory()->create();

        $this->actingAs($user)->getJson('/api/invitations')->assertNotFound();
    }

    public function test_a_firm_with_the_module_gets_its_list()
    {
        $user = $this->switchedOn(User::factory()->create());

        $this->actingAs($user)
            ->getJson('/api/invitations')
            ->assertOk()
            ->assertExactJson(['invitations' => []]);
    }

    public function test_another_firms_module_does_not_open_it()
    {
        $this->switchedOn(User::factory()->create());
        $outsider = User::factory()->create();

        $this->actingAs($outsider)->getJson('/api/invitations')->assertNotFound();
    }

    public function test_it_needs_a_signed_in_user()
    {
        $this->getJson('/api/invitations')->assertUnauthorized();
    }

    public function test_the_user_endpoint_lists_the_firms_modules()
    {
        $user = User::factory()->create();
        $user->corporation->modules()->create(['module' => Module::Email]);
        $this->switchedOn($user);

        $modules = $this->actingAs($user)->getJson('/api/user')->assertOk()->json('modules');

        $this->assertEqualsCanonicalizing(['email', 'invitations'], $modules);
    }

    public function test_the_user_endpoint_lists_no_modules_for_a_bare_firm()
    {
        $user = User::factory()->create();

        $this->actingAs($user)
            ->getJson('/api/user')
            ->assertOk()
            ->assertJsonPath('modules', [])
            ->assertJsonMissingPath('corporation');
    }

    public function test_it_can_be_switched_on_and_off_without_an_address()
    {
        $corporation = Corporation::factory()->create();

        $this->artisan('app:enable-module', [
            '--corporation' => (string) $corporation->id,
            '--module' => 'invitations',
        ])
            ->doesntExpectOutputToContain('address yet')
            ->assertSuccessful();

        $this->assertTrue($corporation->fresh()->hasModule(Module::Invitations));

        $this->artisan('app:disable-module', [
            '--corporation' => (string) $corporation->id,
            '--module' => 'invitations',
        ])->assertSuccessful();

        $this->assertFalse($corporation->fresh()->hasModule(Module::Invitations));
    }

    public function test_it_is_a_feature_module_with_no_address_space()
    {
        $this->assertNull(Module::Invitations->addressType());
    }
}
