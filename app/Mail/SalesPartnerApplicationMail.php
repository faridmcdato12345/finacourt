<?php

namespace App\Mail;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

class SalesPartnerApplicationMail extends Mailable implements ShouldQueue
{
    use Queueable, SerializesModels;

    /** @param array{subject: string, heading: string, body: string, action_url?: string, action_label?: string} $mailContent */
    public function __construct(public readonly array $mailContent)
    {
        $this->onQueue('emails')->afterCommit();
    }

    public function envelope(): Envelope { return new Envelope(subject: $this->mailContent['subject']); }
    public function content(): Content { return new Content(view: 'emails.sales-partner-application', with: ['mailContent' => $this->mailContent]); }
}
