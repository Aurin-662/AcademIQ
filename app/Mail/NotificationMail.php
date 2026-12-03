<?php

namespace App\Mail;

use Illuminate\Mail\Mailable;

class NotificationMail extends Mailable
{
    public function __construct(public string $heading, public string $body, public ?string $link = null) {}

    public function build()
    {
        return $this->subject($this->heading.' · AcademiQ')->text('mail.notification');
    }
}
