<?php

namespace App\Console\Commands;

use App\Enums\SubscriberStatus;
use App\Mail\SubscriptionConfirmation;
use App\Models\Subscriber;
use App\Services\SubscriberPrivacy;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;

/**
 * Injects a sign-up the way the public form does, and nothing more: the person is created as
 * pending, the double opt-in email can be sent, and the sign-up is confirmed. Whatever happens
 * next — welcome automations, the emails they queue — belongs to the scheduled runner.
 *
 * Use an address you can read. An address on the suppression list may sign up again, exactly as on
 * the public form: confirming is the person's own choice and lifts the block. Running it again for
 * an address that is already there starts that person over — pending, then confirmed now — so an
 * automation that looks at people confirmed after it was switched on sees them again.
 */
class UatSignUp extends Command
{
    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'newsletter:uat-signup
                            {email : The address that signs up; use one you can read}
                            {--name= : The name of the person}
                            {--no-confirm : Stop at the double opt-in email instead of confirming right away}
                            {--opt-in-email : Also send the double opt-in email when confirming right away}';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Register a sign-up for UAT (pending or confirmed) and leave the rest to the scheduled automation runner';

    /**
     * Execute the console command.
     */
    public function handle(SubscriberPrivacy $privacy): int
    {
        $email = strtolower(trim((string) $this->argument('email')));

        $validator = Validator::make(['email' => $email], ['email' => ['required', 'email', 'max:255']]);

        if ($validator->fails()) {
            $this->error($validator->errors()->first('email'));

            return self::FAILURE;
        }

        $subscriber = Subscriber::withTrashed()->where('email', $email)->first() ?? new Subscriber(['email' => $email]);

        if ($subscriber->trashed()) {
            $subscriber->restore();
        }

        $token = Str::random(64);

        // What the public form does first: the person is pending until the link is followed.
        $subscriber->fill([
            'name' => (string) ($this->option('name') ?: $subscriber->name ?: 'UAT Signup'),
            'locale' => $subscriber->locale ?: 'en',
            'status' => SubscriberStatus::Pending,
            'confirmation_token' => $token,
            'unsubscribed_at' => null,
            'unsubscribe_reason' => null,
            'unsubscribe_comment' => null,
            'paused_until' => null,
        ])->save();

        $privacy->requested($subscriber, request(), __('Subscription form, confirmed by the link sent by email (double opt-in).'));

        // The link is only worth sending if it can be clicked: a sign-up that is confirmed at once
        // skips it unless whoever runs the UAT wants to see that email as well.
        if ($this->option('no-confirm') || $this->option('opt-in-email')) {
            Mail::to($subscriber->email)->locale($subscriber->locale)->send(new SubscriptionConfirmation($subscriber));

            $this->line("  Double opt-in email sent to {$subscriber->email}");
        } else {
            $this->line('  Double opt-in email skipped: the sign-up is confirmed right away (use --opt-in-email to send it too).');
        }

        if ($this->option('no-confirm')) {
            $this->newLine();
            $this->line('Confirmation link:');
            $this->line('  '.route('subscribe.confirm', ['token' => $token]));
            $this->newLine();
            $this->line('After following it, run `php artisan schedule:run` so the automation runner picks the sign-up up, and keep a queue worker running so the emails leave.');

            return self::SUCCESS;
        }

        // Following the link in that email.
        $subscriber->update([
            'status' => SubscriberStatus::Confirmed,
            'confirmed_at' => now(),
            'confirmation_token' => null,
        ]);

        $privacy->lift($subscriber->email);

        $this->newLine();
        $this->table(['Sign-up', 'Value'], [
            ['Email', $subscriber->email],
            ['Name', (string) $subscriber->name],
            ['Status', $subscriber->status->value],
            ['Confirmed at', (string) $subscriber->confirmed_at?->toIso8601String()],
        ]);
        $this->newLine();
        $this->line('The sign-up is registered. To let the scheduled automation runner pick it up now, run:');
        $this->line('  php artisan schedule:run');
        $this->line('The emails it queues are only sent while a queue worker runs, so keep one going:');
        $this->line('  php artisan queue:work --queue=default');

        return self::SUCCESS;
    }
}
