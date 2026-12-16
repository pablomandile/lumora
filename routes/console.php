<?php

use App\Enums\GenerationStatus;
use App\Enums\UserRole;
use App\Models\AppSetting;
use App\Models\Attachment;
use App\Models\Image;
use App\Models\User;
use App\Services\Generations\GenerationService;
use App\Services\Generations\QuotaExceededException;
use App\Services\ImageEngine\GpuMonitor;
use Illuminate\Console\Command;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

Artisan::command('lumora:make-admin {email}', function (string $email) {
    $user = User::where('email', $email)->first();

    if (! $user) {
        $this->error("No existe un usuario con el email {$email}.");

        return 1;
    }

    $user->forceFill(['role' => UserRole::Admin])->save();
    $user->approve();
    $this->info("{$user->name} ahora es administrador.");

    return 0;
})->purpose('Convierte en administrador (aprobado) a un usuario existente');

Artisan::command('gpu:probe', function (GpuMonitor $monitor) {
    $status = $monitor->refresh();
    $this->line(sprintf(
        '%s — %s%s',
        $status->state,
        $status->message,
        $status->latencyMs !== null ? " ({$status->latencyMs} ms)" : '',
    ));

    return $status->isOnline() ? 0 : 1;
})->purpose('Consulta el estado de la placa y lo guarda para el indicador');

Artisan::command('images:prune {--dry-run : Solo muestra cuántas se borrarían}', function () {
    // Las que borró el usuario se eliminan del todo al vencer la papelera,
    // haya o no retención configurada.
    $trash = Image::onlyTrashed()->where('deleted_at', '<', now()->subDays(Image::TRASH_DAYS));

    if (! $this->option('dry-run')) {
        $trash->each(fn (Image $i) => $i->forceDelete());
    }

    $days = AppSetting::retentionDays();

    if ($days <= 0) {
        $this->info('La retención está desactivada: solo se vació la papelera.');

        return 0;
    }

    $query = Image::withTrashed()
        ->where('favorite', false)
        ->where('created_at', '<', now()->subDays($days));

    if ($this->option('dry-run')) {
        $this->info("Se borrarían {$query->count()} imágenes de más de {$days} días.");

        return 0;
    }

    $deleted = 0;
    $query->chunkById(200, function ($images) use (&$deleted) {
        foreach ($images as $image) {
            $image->forceDelete();
            $deleted++;
        }
    });

    $this->info("Se borraron {$deleted} imágenes de más de {$days} días.");

    return 0;
})->purpose('Borra las imágenes más viejas que la retención configurada (salvo favoritas)');

Artisan::command('lumora:generate {email} {prompt} {--aspect=1:1} {--seed=} {--wait : Procesa la cola y espera el resultado}', function (GenerationService $service, string $email, string $prompt) {
    $user = User::where('email', $email)->first();

    if (! $user) {
        $this->error("No existe un usuario con el email {$email}.");

        return 1;
    }

    try {
        $generation = $service->create($user, [
            'prompt' => $prompt,
            'aspect' => is_string($aspect = $this->option('aspect')) ? $aspect : '1:1',
            'seed' => is_numeric($seed = $this->option('seed')) ? (int) $seed : null,
        ]);
    } catch (QuotaExceededException $e) {
        $this->error($e->getMessage());

        return 1;
    }

    $this->info("Generación {$generation->id} encolada ({$generation->width}×{$generation->height}).");

    if (! $this->option('wait')) {
        return 0;
    }

    $this->call('queue:work', ['--stop-when-empty' => true]);
    $generation->refresh();

    if ($generation->status !== GenerationStatus::Done) {
        $this->error("Terminó como «{$generation->status->label()}»: {$generation->error}");

        return 1;
    }

    $this->info("Lista en {$generation->run_seconds} s, seed {$generation->seed}: storage/app/private/{$generation->image->path}");

    return 0;
})->purpose('Genera una imagen desde la terminal (para probar la placa)');

Artisan::command('attachments:prune {--dry-run : Solo muestra cuántas se borrarían}', function () {
    // Una imagen de entrada se conserva mientras la necesite algún pedido: uno
    // pendiente o fallido (para reintentar), o uno cuya imagen siga en la
    // galería o en la papelera. Cuando la imagen se borra del todo (papelera
    // vencida, retención, conversación eliminada), la foto se va con ella.
    // El margen de un día cubre las que se están por usar.
    $query = Attachment::query()
        ->where('created_at', '<', now()->subDay())
        ->whereDoesntHave('generations', fn ($g) => $g->where(
            fn ($q) => $q->where('status', '!=', GenerationStatus::Done->value)
                ->orWhereHas('image', fn ($i) => $i->withTrashed()),
        ));

    if ($this->option('dry-run')) {
        $this->info("Se borrarían {$query->count()} imágenes de entrada.");

        return 0;
    }

    $deleted = 0;
    $query->chunkById(200, function ($attachments) use (&$deleted) {
        foreach ($attachments as $attachment) {
            $attachment->delete();
            $deleted++;
        }
    });

    $this->info("Se borraron {$deleted} imágenes de entrada que ya no usa ningún pedido.");

    return 0;
})->purpose('Borra las imágenes de entrada (fotos subidas) que ya no usa ningún pedido');

/*
 * Las tareas corren con `Schedule::call()` y no con `Schedule::command()`:
 * `command()` lanza otro PHP con proc_open, y en el hosting compartido el límite
 * de procesos lo rechaza cada tanto (`posix_spawn() failed: Operation not
 * permitted`): el log dice que la tarea falló, pero nunca arrancó. `call()` corre
 * en el mismo proceso. El `name()` es obligatorio para `withoutOverlapping()` y
 * es lo que muestra `schedule:list`.
 */
$tarea = fn (string $comando): Closure => fn (): bool => Artisan::call($comando) === Command::SUCCESS;

// Con la PC apagada `gpu:probe` sale con 1: es un estado normal, no una tarea fallida.
Schedule::call(function () {
    Artisan::call('gpu:probe');
})->name('gpu:probe')->everyMinute()->withoutOverlapping();
Schedule::call($tarea('images:prune'))->name('images:prune')->dailyAt('04:00');
Schedule::call($tarea('attachments:prune'))->name('attachments:prune')->dailyAt('04:10');
