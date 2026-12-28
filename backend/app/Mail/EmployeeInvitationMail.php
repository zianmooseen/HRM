<?php

namespace App\Mail;

use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

class EmployeeInvitationMail extends Mailable
{
    public function __construct(public readonly string $activationUrl) {}

    public function envelope(): Envelope
    {
        return new Envelope(subject: 'Create your HRM employee login');
    }

    public function content(): Content
    {
        return new Content(text: 'mail.employee-invitation');
    }
}
