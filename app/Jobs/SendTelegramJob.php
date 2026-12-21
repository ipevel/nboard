<?php

namespace App\Jobs;

use App\Services\TelegramService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\Log;
use Illuminate\Queue\SerializesModels;

class SendTelegramJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;
    protected $telegramId;
    protected $text;

    public $tries = 3;
    public $timeout = 10;

    /**
     * Create a new job instance.
     *
     * @return void
     */
    public function __construct(int $telegramId, string $text)
    {
        $this->onQueue('send_telegram');
        $this->telegramId = $telegramId;
        $this->text = $text;
    }

    /**
     * Execute the job.
     *
     * @return void
     */
    public function handle()
    {
        $telegramService = new TelegramService();
        try {
            $telegramService->sendMessage($this->telegramId, $this->text, 'markdown');
        } catch (\Throwable $e) {
            $message = $e->getMessage();
            $permanent = str_contains($message, 'bot was blocked by the user')
                || str_contains($message, 'chat not found')
                || str_contains($message, 'bot was kicked')
                || str_contains($message, 'user is deactivated')
                || str_contains($message, "bot can't initiate conversation");

            if ($permanent) {
                Log::warning('Telegram 用户不可达，已跳过通知', [
                    'telegram_id' => $this->telegramId,
                    'error' => $message,
                ]);
                return;
            }

            throw $e;
        }
    }
}
