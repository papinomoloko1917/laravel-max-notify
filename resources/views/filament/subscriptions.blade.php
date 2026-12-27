<x-filament-panels::page>
<div wire:poll.5s class="subs">
<style>
.subs{display:grid;grid-template-columns:minmax(0,1fr);gap:16px;--line:#dde2e8;--dim:#526379;--surface:white;--good:#087354;--warn:#a34015;font-size:14px;line-height:1.55}
.dark .subs{--line:#3a404b;--dim:#acb8ca;--surface:#18181b;--good:#58d8ae;--warn:#ffc075}
.subs article{padding:18px;border:1px solid var(--line);border-radius:14px;background:var(--surface)}
.subs .line{display:flex;align-items:center;justify-content:space-between;gap:12px;flex-wrap:wrap}
.subs .actions{display:flex;flex-wrap:wrap;gap:8px;align-items:center}
.subs strong{font-size:16px}
.subs small{display:block;color:var(--dim);font-size:12px}
.subs dl{display:grid;grid-template-columns:repeat(auto-fit,minmax(145px,1fr));gap:12px;margin:16px 0;padding:14px 0;border-block:1px solid var(--line)}
.subs dt{color:var(--dim);font-size:12px}
.subs dd{overflow-wrap:anywhere}
.subs .warning{color:var(--warn)}
.subs .ok{color:var(--good)}
.subs select{background:var(--surface);border:1px solid var(--line);border-radius:8px;padding:6px 12px}
.subs a{font-weight:550;text-decoration:underline;text-underline-offset:3px}
.subs .report{margin:12px 0;overflow-wrap:anywhere}
</style>
@php
$states=['connected'=>'Подключено','disconnected'=>'Нет соединения','starting'=>'Запуск','connecting'=>'Подключение','reconnecting'=>'Переподключение','stopping'=>'Остановка','authentication_failed'=>'Ошибка авторизации','configuration_error'=>'Ошибка настроек','stale'=>'Данные устарели','stopped'=>'Остановлено','unknown'=>'Нет данных','backoff'=>'Пауза после сбоя','waiting'=>'Ожидает ресурсов','external'=>'Занято другим процессом'];
$time=fn($v)=>$v?now()->setTimestamp($v)->format('d.m H:i:s'):'—';
@endphp
<article>
<div class="line"><strong class="{{ $pulse[0]==='ok'?'ok':'warning' }}">● Менеджер · {{ $pulse[0]==='ok'?'работает':($states[$pulse[0]]??'Нет данных') }}</strong><small>Heartbeat {{ $pulse[1] }} · обновление каждые 5 с</small></div>
<p style="margin:10px 0">Запуск не переключает маршрут. Остановка рабочей подписки прервёт приём новых событий. Принятые задания останутся в очереди.</p>
<div class="actions"><label>Диагностика <select wire:model="minutes">@foreach([1,3,5,10] as $n)<option value="{{ $n }}">{{ $n }} мин</option>@endforeach</select></label>
<label><input type="checkbox" wire:model="first"> До первого подходящего события</label>
@if($camera||$device)<a href="{{ \App\Filament\Pages\Subscriptions::getUrl() }}">Все источники</a>@endif</div>
@if($notice)<p role="status" class="warning">{{ $notice }}</p>@endif
</article>
@forelse($rows as $item)
@php
$s=$item['s']; $c=$item['c']; $metrics=$item['metrics']; $report=$item['report'];
$running=($c->desired??'stopped')==='running'; $diag=isset($c->until_at);
$buttons=$running?($diag?['end'=>'Остановить диагностику']:['stop'=>'Остановить','restart'=>'Перезапустить']):['start'=>'Запустить','diagnose'=>'Запустить диагностику'];
@endphp
<article wire:key="source-{{ $s->id }}">
<div class="line"><div><strong>{{ $s->camera->name }} · канал {{ $s->source_channel }}</strong>
<small>{{ $s->dahuaDevice?->name??'Нет устройства' }} · №{{ $s->id }} · {{ $s::ANALYTICS_ORIGINS[$s->analytics_origin] }}</small></div>
<b class="{{ $item['actual']==='connected'?'ok':'warning' }}">● {{ $states[$item['actual']]??'Нет данных' }}</b></div>
<dl>
@foreach([
'Событие'=>$s->event_code,'RuleID'=>$s->hardware_rule_id,'Режим'=>['active'=>'Рабочий','disabled'=>'Отключён','diagnostic'=>'Диагностический'][$s->mode],
'Запрошено'=>$diag?'Диагностика до '.$time($c->until_at):($running?'Работа':'Остановка'),
'Heartbeat'=>$time($metrics['heartbeat']),'Подключение'=>$time($c->connected_at??null),'Последнее событие'=>$s->latestObservation?->received_at?->format('d.m H:i:s'),
'Время работы'=>$item['owner']&&isset($c->started_at)?max(0,time()-$c->started_at).' с':'—','Переподключения'=>$metrics['reconnect'],'Следующий запуск'=>$time($c->next_at??null),'Причина'=>$c->error??$metrics['error'],'Команда / применено'=>($c->revision??0).' / '.($c->applied??0)
] as $label=>$value)<div><dt>{{ $label }}</dt><dd>{{ $value??'—' }}</dd></div>@endforeach
</dl>
@if($report)
<div class="report">Digest {{ $report['digest']?'✓':'—' }} · Heartbeat {{ $report['heartbeat']?'✓':'—' }}
@if(isset($report['overview']))
· {{ $report['code'] }} · Channel {{ $report['channel'] }} · RuleID {{ $report['rule'] }} · Action {{ $report['action']??'—' }} · Object.Action {{ $report['object']??'—' }}
<br>JPEG проверен · Обзор {{ implode(' × ',$report['overview']) }} · Объект {{ isset($report['target'])?implode(' × ',$report['target']):'—' }} · Коррекция {{ $report['corrected']?'да':'нет' }}
@endif</div>
@endif
<div class="actions">
@foreach($buttons+['check'=>'Проверить конфигурацию'] as $op=>$label)
<x-filament::button wire:key="{{ $s->id }}-{{ $op }}-{{ $c->revision??0 }}" wire:click="command({{ $s->id }},'{{ $op }}',{{ $c->revision??0 }})" wire:confirm="{{ $label }} · №{{ $s->id }}? {{ in_array($op,['stop','restart'])?'Возможен пропуск событий.':($op==='start'?'Активный маршрут может отправлять уведомления.':'') }}" color="{{ $op==='stop'?'danger':($op==='start'?'primary':'gray') }}">{{ $label }}</x-filament::button>
@endforeach
<a href="{{ \App\Filament\Resources\Cameras\CameraResource::getUrl('view',['record'=>$s->camera_id]) }}">Открыть камеру</a>
<a href="{{ route('events.index',['camera'=>$s->camera_id]) }}">Открыть журнал событий</a>
</div>
</article>
@empty<article>Нет источников CGI. Добавьте источник в карточке камеры.</article>@endforelse
</div>
</x-filament-panels::page>
