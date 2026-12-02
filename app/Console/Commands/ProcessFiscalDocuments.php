<?php

namespace App\Console\Commands;

use App\Services\Fiscal\FiscalDocuments;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('fiscal:process')]
#[Description('Envia e consulta notas fiscais pendentes e enfileira vendas pagas das lojas com emissão automática')]
class ProcessFiscalDocuments extends Command
{
    /**
     * Execute the console command.
     */
    public function handle(FiscalDocuments $documents): int
    {
        $this->info('Notas processadas: '.$documents->run());

        return self::SUCCESS;
    }
}
