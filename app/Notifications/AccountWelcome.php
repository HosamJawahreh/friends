<?php

namespace App\Notifications;

use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

class AccountWelcome extends Notification
{
    public function __construct(
        public string $name,
        public string $email,
        public string $passwordSetupUrl,
        public string $loginUrl,
    ) {}

    /**
     * Get the notification's delivery channels.
     *
     * @return array<int, string>
     */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    /**
     * Get the mail representation of the notification.
     */
    public function toMail(object $notifiable): MailMessage
    {
        return (new MailMessage)
            ->subject('Welcome to Friends TV')
            ->greeting('Welcome to Friends TV, '.$this->name)
            ->line('Your Friends TV account is ready.')
            ->line('Sign-in email: '.$this->email)
            ->line('Choose a password using the secure, one-time link below. For your security, your password is never sent by email.')
            ->action('Set your password', $this->passwordSetupUrl)
            ->line('After setting your password, sign in at '.$this->loginUrl)
            ->line('This setup link expires in '.(int) config('auth.passwords.users.expire', 60).' minutes.');
    }

    /**
     * Get the array representation of the notification.
     *
     * @return array<string, mixed>
     */
    public function toArray(object $notifiable): array
    {
        return [];
    }
}
