<?php

namespace App\Console\Commands;

use App\Services\WhatsappConnections;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('whatsapp:reconcile')]
#[Description('Confere o estado das conexões de WhatsApp com o servidor Evolution e registra quedas de sessão')]
class ReconcileWhatsapp extends Command
{
    /**
     * Execute the console command.
     */
    public function handle(WhatsappConnections $connections): int
    {
        $this->info('Conexões verificadas: '.$connections->reconcile());

        return self::SUCCESS;
    }
}
