<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\Mail;
use Throwable;

/** Proves the mail settings work, without waiting for a real event. */
class MailTestCommand extends Command
{
    protected $signature = 'mail:test {email : Where to send the test message}';

    protected $description = 'Send a test email through the configured mailer';

    public function handle(): int
    {
        $to = $this->argument('email');
        $mailer = config('mail.default');

        try {
            Mail::raw("This is a test message from ".config('app.name').". Email is working.", function ($message) use ($to) {
                $message->to($to)->subject(config('app.name').' test email');
            });
        } catch (Throwable $e) {
            $this->error("Sending through \"{$mailer}\" failed: {$e->getMessage()}");

            return self::FAILURE;
        }

        $this->info("Sent to {$to} through \"{$mailer}\".");

        return self::SUCCESS;
    }
}
