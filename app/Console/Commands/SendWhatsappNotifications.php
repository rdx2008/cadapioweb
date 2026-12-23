<?php

namespace App\Console\Commands;

use App\Services\WhatsappNotifications;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('whatsapp:send')]
#[Description('Envia os avisos de pedido na fila do WhatsApp, uma única vez cada, respeitando o limite por empresa')]
class SendWhatsappNotifications extends Command
{
    /**
     * Execute the console command.
     */
    public function handle(WhatsappNotifications $notifications): int
    {
        $this->info('Mensagens processadas: '.$notifications->process());

        return self::SUCCESS;
    }
}
