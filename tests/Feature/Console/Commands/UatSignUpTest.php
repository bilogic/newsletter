<?php

namespace Tests\Feature\Console\Commands;

use App\Enums\SubscriberStatus;
use App\Mail\SubscriptionConfirmation;
use App\Models\Automation;
use App\Models\AutomationRun;
use App\Models\Message;
use App\Models\MessageSend;
use App\Models\Subscriber;
use App\Models\Suppression;
use App\Services\SubscriberPrivacy;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

class UatSignUpTest extends TestCase
{
    use RefreshDatabase;

    private Automation $automation;

    protected function setUp(): void
    {
        parent::setUp();

        Mail::fake();

        // An active welcome automation is there: the command must not touch it.
        $welcome = Message::factory()->create(['subject' => 'Welcome to the UAT']);

        $this->automation = Automation::query()->create([
            'name' => 'UAT welcome',
            'status' => Automation::ACTIVE,
            'trigger' => 'subscribed',
            'steps' => [
                ['type' => 'send', 'message_id' => $welcome->id],
                ['type' => 'wait', 'amount' => 2, 'unit' => 'days'],
            ],
            'activated_at' => now()->subDay(),
        ]);
    }

    public function test_it_registers_a_confirmed_sign_up_and_leaves_automations_to_the_runner(): void
    {
        $this->artisan('newsletter:uat-signup', ['email' => 'tester@example.com', '--name' => 'UAT Tester'])->assertSuccessful();

        $subscriber = Subscriber::query()->where('email', 'tester@example.com')->firstOrFail();

        $this->assertSame(SubscriberStatus::Confirmed, $subscriber->status);
        $this->assertNull($subscriber->confirmation_token);
        $this->assertNotNull($subscriber->confirmed_at);
        $this->assertSame('UAT Tester', $subscriber->name);
        $this->assertTrue($subscriber->consents()->whereNotNull('granted_at')->whereNull('revoked_at')->exists());

        Mail::assertNothingSent();

        $this->assertSame(0, AutomationRun::count(), 'The command must not enrol anybody itself.');
        $this->assertSame(0, MessageSend::count(), 'The command must not queue any email itself.');
    }

    public function test_it_can_send_the_opt_in_email_while_confirming_right_away(): void
    {
        $this->artisan('newsletter:uat-signup', ['email' => 'both@example.com', '--opt-in-email' => true])->assertSuccessful();

        $this->assertSame(SubscriberStatus::Confirmed, Subscriber::query()->where('email', 'both@example.com')->firstOrFail()->status);
        Mail::assertSent(SubscriptionConfirmation::class, fn (SubscriptionConfirmation $mail): bool => $mail->hasTo('both@example.com'));

        $this->assertSame(0, AutomationRun::count());
    }

    public function test_it_can_stop_at_the_double_opt_in_email(): void
    {
        $this->artisan('newsletter:uat-signup', ['email' => 'pending@example.com', '--no-confirm' => true])->assertSuccessful();

        $subscriber = Subscriber::query()->where('email', 'pending@example.com')->firstOrFail();

        $this->assertSame(SubscriberStatus::Pending, $subscriber->status);
        $this->assertNotNull($subscriber->confirmation_token);
        $this->assertNull($subscriber->confirmed_at);

        Mail::assertSent(SubscriptionConfirmation::class, fn (SubscriptionConfirmation $mail): bool => $mail->hasTo('pending@example.com'));

        $this->assertSame(0, AutomationRun::count());
        $this->assertSame(0, MessageSend::count());
    }

    public function test_it_registers_a_suppressed_address_like_the_public_form_does(): void
    {
        $privacy = app(SubscriberPrivacy::class);
        $privacy->suppress('blocked@example.com', Suppression::MANUAL);

        $this->artisan('newsletter:uat-signup', ['email' => 'blocked@example.com'])->assertSuccessful();

        $subscriber = Subscriber::query()->where('email', 'blocked@example.com')->firstOrFail();

        $this->assertSame(SubscriberStatus::Confirmed, $subscriber->status);

        // Confirming is the person's own choice: the same double opt-in the public form uses lifts it.
        $this->assertFalse($privacy->isSuppressed('blocked@example.com'));

        $this->assertSame(0, AutomationRun::count());
        $this->assertSame(0, MessageSend::count());
    }
}
