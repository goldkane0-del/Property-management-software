<?php

namespace App\Mail;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

/** Tells a staff member that work is theirs. Holds no tenant models. */
class WorkAssigned extends Mailable implements ShouldQueue
{
    use Queueable;

    public function __construct(public readonly string $title, public readonly string $url)
    {
        // Sent only once the assignment has been committed.
        $this->afterCommit();
    }

    public function envelope(): Envelope
    {
        return new Envelope(subject: 'Work assigned to you');
    }

    public function content(): Content
    {
        return new Content(htmlString: '<p>'.e($this->title).'</p><p><a href="'.e($this->url).'">Open your work</a></p>');
    }
}
