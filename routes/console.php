<?php

use App\Models\User;
use App\Services\BusinessIntelligence;
use App\Services\CampaignDelivery;
use App\Services\CustomerLoyalty;
use App\Services\DispatchService;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schedule;

Artisan::command('app:admin {email} {--name=Administrador}', function () {
    $email = $this->argument('email');
    if (! filter_var($email, FILTER_VALIDATE_EMAIL)) {
        return $this->error('E-mail inválido.');
    }if (User::where('email', $email)->exists()) {
        return $this->error('Usuário já existe.');
    }$password = $this->secret('Senha (mínimo 12 caracteres)');
    if (strlen($password ?? '') < 12) {
        return $this->error('Senha muito curta.');
    }$u = new User;
    $u->name = $this->option('name');
    $u->email = $email;
    $u->password = $password;
    $u->role = 'admin';
    $u->save();
    $this->info('Administrador criado.');
});
Artisan::command('dispatch:tick', function (DispatchService $s) {
    DB::table('rides')->whereIn('status', ['searching', 'offered', 'broadcast'])->orderBy('id')->pluck('id')->each(fn ($id) => $s->dispatch($id));
    $this->info('Despacho reconciliado.');
});
Artisan::command('loyalty:sync', function (CustomerLoyalty $loyalty, BusinessIntelligence $bi): void {
    $this->info($loyalty->sync($bi).' créditos registrados.');
});
Schedule::command('loyalty:sync')->everyFiveMinutes()->withoutOverlapping(15)->runInBackground();

Schedule::command('dispatch:tick')->everyTenSeconds()->withoutOverlapping();
Schedule::command('payments:sync')->everyThirtySeconds()->withoutOverlapping(5)->runInBackground();
Schedule::command('finance:recurrences')->hourly()->withoutOverlapping(10)->runInBackground();
Schedule::command('ifood:sync')->everyThirtySeconds()->withoutOverlapping(10)->runInBackground();
Artisan::command('campaigns:send', function (CampaignDelivery $delivery): void {
    $this->info($delivery->process().' tentativa(s) de envio de campanha.');
});
Schedule::command('campaigns:send')->everyMinute()->withoutOverlapping(10)->runInBackground();

Schedule::command('whatsapp:send')->everyTenSeconds()->withoutOverlapping(5)->runInBackground();
Schedule::command('whatsapp:reconcile')->everyMinute()->withoutOverlapping(5)->runInBackground();
Schedule::command('fiscal:process')->everyThirtySeconds()->withoutOverlapping(5)->runInBackground();
Schedule::command('ifood:send-commands')->everyTenSeconds()->withoutOverlapping(5)->runInBackground();

Schedule::call(fn () => DB::table('catalog_imports')->where('state', 'draft')->where('expires_at', '<', now())->whereNotNull('payload')->update(['payload' => null, 'state' => 'expired', 'updated_at' => now()]))->hourly()->name('catalog-imports:expire')->withoutOverlapping();
