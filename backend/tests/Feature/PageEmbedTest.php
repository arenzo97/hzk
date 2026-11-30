<?php

namespace Tests\Feature;

use App\Filament\Resources\Embeds\Pages\CreateEmbed;
use App\Filament\Resources\PageResource\Pages\EditPage;
use App\Models\Embed;
use App\Models\Page;
use App\Models\User;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class PageEmbedTest extends TestCase
{
    use RefreshDatabase;

    protected User $admin;

    protected const CODE = '<iframe src="https://www.youtube.com/embed/abc123" title="Livestream" allowfullscreen></iframe>';

    protected function setUp(): void
    {
        parent::setUp();

        $this->admin = User::factory()->create();
        $role = Role::create(['name' => 'editor']);
        foreach (['ViewAny:Page', 'View:Page', 'Update:Page', 'Embed:Page', 'ViewAny:Embed', 'Create:Embed'] as $permission) {
            $role->givePermissionTo(Permission::create(['name' => $permission]));
        }
        $this->admin->assignRole($role);

        Filament::setCurrentPanel('admin');
    }

    protected function embed(string $title = 'Livestream'): Embed
    {
        return Embed::create(['title' => $title, 'code' => self::CODE]);
    }

    public function test_pages_have_no_embed_by_default(): void
    {
        Page::factory()->create(['slug' => 'about']);

        $this->getJson('/api/pages/about')->assertOk()->assertJsonPath('embed', null);
    }

    public function test_api_returns_the_embed_code_unchanged(): void
    {
        $embed = $this->embed();
        Page::factory()->create(['slug' => 'about', 'embed_id' => $embed->id]);

        $json = $this->getJson('/api/pages/about')
            ->assertOk()
            ->assertJsonPath('embed.id', $embed->id)
            ->assertJsonPath('embed.title', 'Livestream')
            ->assertJsonPath('embed.code', self::CODE)
            ->json('embed');

        $this->assertArrayNotHasKey('created_at', $json);

        $this->getJson('/api/pages')->assertOk()->assertJsonPath('0.embed.id', $embed->id);
    }

    public function test_one_embed_can_be_used_on_several_pages(): void
    {
        $embed = $this->embed();
        Page::factory()->create(['slug' => 'about', 'embed_id' => $embed->id]);
        Page::factory()->create(['slug' => 'visit', 'embed_id' => $embed->id]);

        $this->getJson('/api/pages/about')->assertJsonPath('embed.id', $embed->id);
        $this->getJson('/api/pages/visit')->assertJsonPath('embed.id', $embed->id);
        $this->assertSame(2, $embed->pages()->count());
    }

    public function test_admin_can_set_change_and_clear_a_page_embed(): void
    {
        $first = $this->embed('Livestream');
        $second = $this->embed('Map');
        $page = Page::factory()->create(['user_id' => $this->admin->id]);

        $this->actingAs($this->admin);

        Livewire::test(EditPage::class, ['record' => $page->getRouteKey()])
            ->fillForm(['embed_id' => $first->id])
            ->call('save')
            ->assertHasNoFormErrors();

        $this->assertTrue($page->refresh()->embed->is($first));

        Livewire::test(EditPage::class, ['record' => $page->getRouteKey()])
            ->assertFormSet(['embed_id' => $first->id])
            ->fillForm(['embed_id' => $second->id])
            ->call('save')
            ->assertHasNoFormErrors();

        $this->assertTrue($page->refresh()->embed->is($second));

        Livewire::test(EditPage::class, ['record' => $page->getRouteKey()])
            ->fillForm(['embed_id' => null])
            ->call('save')
            ->assertHasNoFormErrors();

        $this->assertNull($page->refresh()->embed_id);
    }

    public function test_page_editor_without_embed_permission_cannot_see_or_change_the_embed(): void
    {
        $embed = $this->embed();
        $page = Page::factory()->create(['user_id' => $this->admin->id, 'embed_id' => $embed->id]);

        $role = Role::create(['name' => 'writer']);
        $role->givePermissionTo(['ViewAny:Page', 'View:Page', 'Update:Page']);
        $writer = User::factory()->create();
        $writer->assignRole($role);

        $this->assertFalse($writer->can('embed', Page::class));
        $this->assertTrue($this->admin->can('embed', Page::class));

        $this->actingAs($writer);

        Livewire::test(EditPage::class, ['record' => $page->getRouteKey()])
            ->assertFormFieldHidden('embed_id')
            ->fillForm(['title' => 'Renamed', 'embed_id' => null])
            ->call('save')
            ->assertHasNoFormErrors();

        $page->refresh();
        $this->assertSame('Renamed', $page->title);
        $this->assertSame($embed->id, $page->embed_id);
    }

    public function test_admin_can_create_an_embed(): void
    {
        $this->actingAs($this->admin);

        Livewire::test(CreateEmbed::class)
            ->fillForm(['title' => 'Livestream', 'code' => self::CODE])
            ->call('create')
            ->assertHasNoFormErrors();

        $this->assertDatabaseHas('embeds', ['title' => 'Livestream', 'code' => self::CODE]);
    }

    public function test_embed_requires_a_title_and_code(): void
    {
        $this->actingAs($this->admin);

        Livewire::test(CreateEmbed::class)
            ->fillForm(['title' => '', 'code' => ''])
            ->call('create')
            ->assertHasFormErrors(['title' => 'required', 'code' => 'required']);
    }

    public function test_deleting_an_embed_clears_it_from_its_pages(): void
    {
        $embed = $this->embed();
        $about = Page::factory()->create(['embed_id' => $embed->id]);
        $visit = Page::factory()->create(['embed_id' => $embed->id]);

        $embed->delete();

        $this->assertNull($about->refresh()->embed_id);
        $this->assertNull($visit->refresh()->embed_id);
    }
}
