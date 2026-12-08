<?php

namespace Tests\Feature\Mail;

use App\Mail\NewUserMail;
use App\Models\MailTemplate;
use App\Models\SiteSetting;
use App\Models\User;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class NewUserMailTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Filament::setCurrentPanel('admin');
        SiteSetting::current()->update(['site_name' => 'Example Site']);
    }

    private function sam(array $attributes = []): User
    {
        return User::factory()->create($attributes + ['first_name' => 'Sam', 'last_name' => 'Smith', 'email' => 'sam@example.com']);
    }

    private function useTemplate(string $body, string $subject = 'Welcome to {{ site_name }}'): void
    {
        MailTemplate::findOrCreateFor(NewUserMail::class)->update(['subject' => $subject, 'html_template' => $body]);
    }

    private function tag(string $id): string
    {
        return '<span data-type="mergeTag" data-id="'.$id.'">'.$id.'</span>';
    }

    public function test_renders_merge_tags_and_values(): void
    {
        $this->useTemplate('<p>Hi '.$this->tag('first_name').' ('.$this->tag('email').')</p>');

        $mail = (new NewUserMail($this->sam()))->build();

        $this->assertStringContainsString('Hi Sam (sam@example.com)', $mail->render());
        $this->assertTrue($mail->hasSubject('Welcome to Example Site'));
    }

    public function test_unknown_merge_tag_is_dropped(): void
    {
        $this->useTemplate('<p>Hi '.$this->tag('first_name').'['.$this->tag('secret').']</p>');

        $html = (new NewUserMail($this->sam()))->build()->render();

        $this->assertStringContainsString('Hi Sam[]', $html);
        $this->assertStringNotContainsString('secret', $html);
    }

    public function test_values_are_escaped_and_not_expanded(): void
    {
        $this->useTemplate('<p>Hi '.$this->tag('first_name').'</p>');

        $html = (new NewUserMail($this->sam(['first_name' => '<b>{{ password }}</b>']), 'pw-123'))->build()->render();

        $this->assertStringContainsString('Hi &lt;b&gt;{{ password }}&lt;/b&gt;', $html);
        $this->assertStringNotContainsString('pw-123', $html);
    }

    public function test_password_section_disappears_when_empty(): void
    {
        $user = $this->sam();

        $without = (new NewUserMail($user))->build()->render();
        $with = (new NewUserMail($user, 'pw-123'))->build()->render();

        $this->assertStringNotContainsString('this password', $without);
        $this->assertStringContainsString('this password: pw-123', $with);
    }

    public function test_default_template_is_created_when_missing(): void
    {
        $this->assertSame(0, MailTemplate::count());

        $mail = (new NewUserMail($this->sam()))->build();

        $this->assertStringContainsString('Hi Sam,', $mail->render());
        $this->assertTrue($mail->hasSubject('Welcome to Example Site'));
        $this->assertSame(1, MailTemplate::count());
        $this->assertSame(NewUserMail::defaultSubject(), MailTemplate::first()->subject);
        $this->assertTrue(MailTemplate::first()->isEnabled());
        $this->assertSame([], MailTemplate::first()->alsoSendToRoleIds());
    }

    public function test_placeholders_match_public_properties(): void
    {
        $variables = NewUserMail::getVariables();
        $placeholders = NewUserMail::PLACEHOLDERS;
        sort($variables);
        sort($placeholders);

        $this->assertSame($placeholders, $variables);
    }

    public function test_sign_in_url_and_roles(): void
    {
        $user = $this->sam();
        $user->assignRole(Role::create(['name' => 'editor']), Role::create(['name' => 'author']));

        $mail = new NewUserMail($user);

        $this->assertSame(Filament::getPanel('admin')->getLoginUrl(), $mail->sign_in_url);
        $this->assertSame('author, editor', $mail->roles);
        $this->assertSame('Example Site', $mail->site_name);
    }

    public function test_site_name_falls_back_to_app_name(): void
    {
        config(['app.name' => 'App Name']);
        SiteSetting::current()->update(['site_name' => null]);

        $this->assertSame('App Name', (new NewUserMail($this->sam()))->site_name);
    }

    public function test_has_a_plain_text_part(): void
    {
        $this->useTemplate('<p>Hi '.$this->tag('first_name').'</p><p>Welcome</p>');

        Mail::mailer('array')->to('sam@example.com')->send(new NewUserMail($this->sam()));
        $message = Mail::mailer('array')->getSymfonyTransport()->messages()->last()->getOriginalMessage();
        $text = (string) $message->getTextBody();

        $this->assertStringContainsString('Hi Sam', (string) $message->getHtmlBody());

        $this->assertStringContainsString('Hi Sam', $text);
        $this->assertStringContainsString('Welcome', $text);
        $this->assertStringNotContainsString('<p>', $text);
    }
}
