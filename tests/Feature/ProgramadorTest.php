<?php

use Illuminate\Console\Scheduling\CallbackEvent;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\Artisan;

/*
 * Las tareas programadas corren en el mismo proceso (`Schedule::call`): en el
 * hosting compartido, lanzar otro PHP con `Schedule::command` falla cada tanto por
 * el límite de procesos, y la tarea no llega a arrancar.
 */

it('ninguna tarea programada lanza otro proceso y todas conservan su horario', function () {
    $tareas = collect(app(Schedule::class)->events());

    expect($tareas->mapWithKeys(fn (Event $t): array => [(string) $t->description => $t->expression])->all())->toEqual([
        'gpu:probe' => '* * * * *',
        'images:prune' => '0 4 * * *',
        'attachments:prune' => '10 4 * * *',
    ]);

    foreach ($tareas as $tarea) {
        expect($tarea)->toBeInstanceOf(CallbackEvent::class);
    }
});

it('la PC apagada no marca la consulta de la placa como fallida', function () {
    Artisan::shouldReceive('call')->once()->with('gpu:probe')->andReturn(1);

    $tarea = collect(app(Schedule::class)->events())->firstOrFail(fn (Event $t): bool => $t->description === 'gpu:probe');
    $tarea->run(app());

    expect($tarea->exitCode)->toBe(0);
});
