<?php

namespace App\Mail;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

/** Encrypted on the queue, because the link grants access. Holds no tenant models. */
class TeamInvitation extends Mailable implements ShouldBeEncrypted, ShouldQueue
{
    use Queueable;

    public function __construct(public readonly string $organisationName, public readonly string $url)
    {
        // Sent only once the invitation has been committed.
        $this->afterCommit();
    }

    public function envelope(): Envelope
    {
        return new Envelope(subject: "Invitation to join {$this->organisationName}");
    }

    public function content(): Content
    {
        return new Content(htmlString: '<p>You have been invited to join '.e($this->organisationName).'.</p>'
            .'<p><a href="'.e($this->url).'">Accept the invitation</a></p>'
            .'<p>The link works once and expires in 7 days.</p>');
    }
}
