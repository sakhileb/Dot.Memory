<?php

namespace App\Notifications;

use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * EA-7 (E-01): something an operator has to look at. Shown in the bell (database) and sent by mail. Plain words, one
 * next step, a link to the page that shows it; never a record's content, a token or a person's data.
 */
class OperatorAlert extends Notification
{
    public function __construct(
        public string $title,
        public string $body,
        public string $action,
        public string $url,
        public string $kind,
    ) {}

    /** @return list<string> */
    public function via(object $notifiable): array
    {
        return ['database', 'mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        return (new MailMessage)
            ->subject('Dot.Memory: '.$this->title)
            ->greeting($this->title)
            ->line($this->body)
            ->action($this->action, $this->url)
            ->line('You receive this because you are a Dot.Memory operator.');
    }

    /** @return array<string, string> */
    public function toArray(object $notifiable): array
    {
        return ['kind' => $this->kind, 'title' => $this->title, 'message' => $this->body, 'url' => $this->url];
    }
}
