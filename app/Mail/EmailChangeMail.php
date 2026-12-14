<?php

namespace App\Mail;

use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Queue\SerializesModels;

class EmailChangeMail extends Mailable
{
    use Queueable, SerializesModels;

    public function __construct(public string $link) {}

    public function build(): self
    {
        $safeLink = htmlspecialchars($this->link, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        return $this->subject('Confirma el cambio de email de NexoChat')
            ->html('<p>Abre este enlace y pulsa “Confirmar cambio de email” para completar el cambio:</p><p><a href="'.$safeLink.'">Confirmar cambio de email</a></p><p>El enlace vence en 60 minutos.</p>');
    }
}
