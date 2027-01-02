<?php

namespace App\Mail;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

/** Invites a tenant or owner to sign in. Holds no tenant models. */
class PortalInvitation extends Mailable implements ShouldQueue
{
    use Queueable;

    public function __construct(public readonly string $organisation, public readonly string $url)
    {
        $this->afterCommit();
    }

    public function envelope(): Envelope
    {
        return new Envelope(subject: "Your {$this->organisation} portal");
    }

    public function content(): Content
    {
        return new Content(htmlString: '<p>'.e($this->organisation).' has invited you to their portal.</p>'
            .'<p><a href="'.e($this->url).'">Set up your access</a> (valid for 7 days)</p>');
    }
}
