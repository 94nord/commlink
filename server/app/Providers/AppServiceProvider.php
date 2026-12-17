<?php

namespace App\Providers;

use App\Enums\Channel;
use App\Inbox\ChannelRegistry;
use App\Inbox\Email\EmailChannelAdapter;
use App\Inbox\Email\Transport\EmailTransport;
use App\Inbox\Email\Transport\LogEmailTransport;
use App\Inbox\Email\Transport\MailEmailTransport;
use App\Inbox\Email\Transport\MailgunEmailTransport;
use App\Inbox\Email\Verification\DomainVerifier;
use App\Inbox\Email\Verification\MailgunDomainVerifier;
use App\Inbox\Email\Verification\ManualDomainVerifier;
use App\Inbox\Sms\SmsChannelAdapter;
use App\Inbox\Sms\Transport\LogSmsTransport;
use App\Inbox\Sms\Transport\SmsTransport;
use App\Invitations\Actions\BookingAction;
use App\Invitations\Actions\InvitationActionRegistry;
use App\Models\InvitationRecipient;
use App\Models\UploadLink;
use App\Support\FrontendUrl;
use App\Tags\TagPalette;
use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Client\Factory as HttpFactory;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;
use InvalidArgumentException;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        // Per request (and per queued job): a tag's colour depends on the
        // firm's other tags, worked out once and dropped afterwards.
        $this->app->scoped(TagPalette::class);

        // How texts actually leave the building — swappable like a mail
        // driver so dev and test need no provider account.
        $this->app->singleton(SmsTransport::class, function (): SmsTransport {
            $transport = config('inbox.sms.transport');

            return match ($transport) {
                'log' => new LogSmsTransport,
                default => throw new InvalidArgumentException("Unknown SMS transport [{$transport}]."),
            };
        });

        $this->app->singleton(EmailTransport::class, function (): EmailTransport {
            $transport = config('inbox.email.transport');

            return match ($transport) {
                'log' => new LogEmailTransport,
                'mail' => new MailEmailTransport($this->app->make('mailer')),
                'mailgun' => new MailgunEmailTransport(
                    $this->app->make(HttpFactory::class),
                    (string) config('inbox.email.mailgun.endpoint'),
                    config('inbox.email.mailgun.api_key'),
                    $this->app->isProduction(),
                    config('inbox.email.mailgun.allowed_recipients'),
                ),
                default => throw new InvalidArgumentException("Unknown email transport [{$transport}]."),
            };
        });

        // Who answers "may we send as this domain?" — Mailgun's domain API,
        // or "manual" where there is no account to ask (dev, tests).
        $this->app->singleton(DomainVerifier::class, function (): DomainVerifier {
            $verifier = config('inbox.email.domain_verifier');

            return match ($verifier) {
                'manual' => new ManualDomainVerifier,
                'mailgun' => new MailgunDomainVerifier(
                    $this->app->make(HttpFactory::class),
                    (string) config('inbox.email.mailgun.endpoint'),
                    config('inbox.email.mailgun.api_key'),
                ),
                default => throw new InvalidArgumentException("Unknown email domain verifier [{$verifier}]."),
            };
        });

        // The channel roster. A new channel is added here and nowhere else
        // in the core.
        $this->app->singleton(ChannelRegistry::class, fn ($app): ChannelRegistry => new ChannelRegistry([
            Channel::Sms->value => $app->make(SmsChannelAdapter::class),
            Channel::Email->value => $app->make(EmailChannelAdapter::class),
        ]));

        // What an invitation's link can ask for. A new action is added here
        // and nowhere else in the invitation layer.
        $this->app->singleton(InvitationActionRegistry::class, fn ($app): InvitationActionRegistry => new InvitationActionRegistry([
            $app->make(BookingAction::class),
        ]));
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        // Optional external reference (X2): host-linked or standalone.
        // Pair with the App\Models\Concerns\HasExternalReference trait.
        Blueprint::macro('externalRef', function () {
            /** @var Blueprint $this */
            return $this->string('external_ref')->nullable()->index();
        });

        // The reset-password page is now client-rendered in web/, not a
        // Laravel route — point the notification email at it directly.
        // An upload token resolves to its link or to nothing. Unknown,
        // expired and used-up all answer the same 404 on purpose: telling
        // them apart would turn this into a way to test tokens for validity.
        Route::bind('uploadLink', fn (string $token) => UploadLink::findUsable($token) ?? abort(404));
        Route::bind('bookingLink', fn (string $token) => InvitationRecipient::findByToken($token) ?? abort(404));

        ResetPassword::createUrlUsing(
            fn ($notifiable, string $token) => FrontendUrl::to("/reset-password/{$token}")
                .'?email='.urlencode($notifiable->getEmailForPasswordReset()),
        );
    }
}
