<?php
namespace App\Notifications;

use Illuminate\Bus\Queueable;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

class EmployeePasswordResetNotification extends Notification
{
    use Queueable;

    public function __construct(private string $url)
    {
    }

    public function via($notifiable)
    {
        return ['mail'];
    }

    public function toMail($notifiable)
    {
        return (new MailMessage)
            ->subject('Сброс пароля — Kurulush Store')
            ->greeting('Здравствуйте' . ($notifiable->name ? ', ' . $notifiable->name : '') . '!')
            ->line('Был запрошен сброс пароля для вашей учётной записи сотрудника.')
            ->action('Сбросить пароль', $this->url)
            ->line('Ссылка действительна 60 минут.')
            ->line('Если вы не запрашивали сброс пароля, просто игнорируйте это письмо — пароль останется прежним.');
    }
}
