<x-filament-widgets::widget>
<div wire:poll.30s class="ops">
<style>
.ops{--edge:#e3e7ed;--bg:white;--muted:#576578;--ink:#172437;--accent:#036d80;--warn:#ad4809;--bad:#be2542;--good:#087553;color:var(--ink);font-size:14px;line-height:1.55;display:grid;gap:16px;min-width:0;grid-template-columns:minmax(0,1fr)}
.dark .ops{--edge:#373d48;--bg:#18181b;--muted:#a9b5c5;--ink:#f1f5f9;--accent:#60d4ed;--warn:#ffbf65;--bad:#ff8498;--good:#5bd9ad}
.ops .box{background:var(--bg);border:1px solid var(--edge);border-radius:14px;padding:17px 20px;min-width:0}
.ops .row{display:flex;align-items:center;justify-content:space-between;gap:10px;flex-wrap:wrap}
.ops .tiles,.ops .grid3,.ops .pair{display:grid;gap:12px;grid-template-columns:repeat(auto-fit,minmax(min(100%,210px),1fr))}
.ops .pair{grid-template-columns:repeat(auto-fit,minmax(min(100%,370px),1fr))}
.ops .grid3{grid-template-columns:repeat(auto-fit,minmax(min(100%,245px),1fr))}
.ops .tile{min-width:0;padding:9px 0;border-bottom:1px solid var(--edge)}
.ops small,.ops .muted{color:var(--muted);font-size:12px}
.ops h3{font-weight:650;font-size:16px}
.ops a:hover,.ops summary:hover{color:var(--accent);text-decoration:underline}
.ops summary{cursor:pointer}
.ops .num{font-variant-numeric:tabular-nums;font-weight:650;font-size:25px;line-height:1.3}
.ops .label{font-weight:600;font-size:13px}
.ops .error,.ops .authentication_failed,.ops .failed,.ops .attention{color:var(--bad)}
.ops .warning,.ops .stale,.ops .retry,.ops .stopped,.ops .disconnected{color:var(--warn)}
.ops .ok,.ops .connected,.ops .sent{color:var(--good)}
.ops .unknown,.ops .disabled{color:var(--muted)}
.ops .bars{display:flex;gap:3px;height:90px;align-items:end;margin-top:12px}
.ops .bars>div{height:100%;display:flex;flex:1;align-items:end;border-bottom:1px solid var(--edge)}
.ops .bars i{display:block;flex:1;border-radius:3px 3px 0 0;background:var(--accent)}
.ops .bar{background:var(--accent);border-radius:3px;height:6px;margin:4px 0 7px}
.ops select{border:1px solid var(--edge);border-radius:8px;background:var(--bg);padding:6px 12px}
.ops table{width:100%;font-size:13px;text-align:left;white-space:nowrap}
.ops td,.ops th{padding:10px 14px 10px 0;border-bottom:1px solid var(--edge)}
.ops th{color:var(--muted);font-weight:500}
.ops .scroll{overflow:auto;max-height:300px}
.ops .details{overflow-wrap:anywhere;max-height:180px;overflow:auto}
@media(max-width:600px){.ops .tiles{grid-template-columns:repeat(2,minmax(0,1fr));gap:7px}.ops .box{padding:12px}.ops .label{font-size:12px}.ops .num{font-size:22px}}
</style>
@if(isset($unavailable))
<div class="box error">Данные мониторинга недоступны. Проверьте PostgreSQL, все 27 миграций и кэш.
<x-filament::button wire:click="refreshPanel">Обновить</x-filament::button></div>
@else
@php
$states=['ok'=>'Работает','warning'=>'Внимание','error'=>'Ошибка','stopped'=>'Остановлено','disabled'=>'Отключено','unknown'=>'Нет данных','stale'=>'Данные устарели','connecting'=>'Подключение','connected'=>'Подключено','disconnected'=>'Нет соединения','authentication_failed'=>'Ошибка авторизации'];
$sent=$delivery['sent']??0;
$bad=$delivery['failed']??0;
$uncertain=$delivery['unknown']??0;
$decided=$sent+$bad;
$journal=route('events.index');
$cameraUrl=fn($id)=>\App\Filament\Resources\Cameras\CameraResource::getUrl('view',['record'=>$id]);
$alerts=[];
if(!$bot)$alerts['Подключите бота MAX']=route('max-bot.edit');
if($backlog||$failed)$alerts['Проверьте очередь и неудачные задания']='#health';
if($components['Диск'][0]==='warning')$alerts['Свободно менее 1 ГиБ']='#health';
if($uncertain)$alerts["Сверьте с получателями · $uncertain"]=route('events.index',['delivery'=>'unknown']);
if($bad)$alerts["Ошибки доставки · $bad"]=route('events.index',['delivery'=>'failed']);
$problem=$alerts||$issues||$components['Очередь БД'][0]==='disabled'||collect($components)->contains(fn($item)=>!in_array($item[0],['ok','disabled']));
@endphp
<div class="row"><div><h3 class="{{ $problem?'warning':'ok' }}">● {{ $problem?'Требуется проверка':'Компоненты работают' }}</h3>
<small>Обновлено {{ now()->format('H:i:s') }} · каждые 30 с</small></div>
<x-filament::button wire:click="refreshPanel" icon="heroicon-m-arrow-path" color="gray">Обновить</x-filament::button></div>
<div class="box tiles">
@foreach([
['Камеры',$total,"Активные · $active",\App\Filament\Resources\Cameras\CameraResource::getUrl()],
['Клиенты MAX',$clients,'Активные получатели',\App\Filament\Resources\Clients\ClientResource::getUrl()],
['События',$events->total,"Обработано · $events->completed · Пропущено · $events->skipped",$journal],
['События сегодня',$events->today,"За 24 часа · $events->recent",'#history'],
['Ожидают обработки',$events->pending,"Задания в очереди · $jobs",$journal.'?status=pending'],
['Ошибки обработки',$events->failed,"Неудачные задания · $failed",$journal.'?status=failed'],
['Устройства Dahua',$devices->total,"Активные · $devices->active",\App\Filament\Resources\DahuaDevices\DahuaDeviceResource::getUrl()],
['Источники CGI',count($sources),"В сети · $online · Ошибки · $errors",'#sources']
] as [$title,$value,$hint,$href])
<a class="tile" href="{{ $href }}"><div class="label">{{ $title }}</div><div class="num">{{ $value }}</div><small>{{ $hint }}</small></a>
@endforeach
</div>
@if($issues||$alerts)
<div class="box">
@foreach($alerts as $title=>$href)<div><a class="attention label" href="{{ $href }}">{{ $title }} ↗</a></div>@endforeach
@if($issues)<details><summary class="warning">Проверить настройки камер · {{ count($issues) }}</summary><div class="details">
@foreach($issues as $id=>$issue)<div><a href="{{ $cameraUrl($id) }}">{{ $issue }} ↗</a></div>@endforeach
</div></details>@endif
</div>
@endif
<div class="box">
<div class="row"><h3>Доставка MAX</h3><span class="muted">Получатели за весь срок хранения</span></div>
<div class="tiles">
@foreach(\App\Models\MaxDelivery::LABELS as $code=>$title)
<a class="row tile {{ $code==='unknown'&&$uncertain?'attention':$code }}" href="{{ route('events.index',['delivery'=>$code]) }}"><span>{{ $title }}</span><b>{{ $delivery[$code]??0 }}</b></a>
@endforeach
</div>
<div style="margin-top:12px">В работе · {{ $pending }} &nbsp; Запланировано повторов · {{ $future }} &nbsp; Проверить оператору · {{ $bad+$uncertain }} &nbsp; Успех · {{ $decided?($bad && round(100*$sent/$decided,1)>=100?'< 100%':round(100*$sent/$decided,1).'%'):'—' }}</div>
<small>Успех среди доставленных и ошибок ({{ $decided }}) · Самая старая в работе {{ $since??'—' }} · Последняя доставка {{ $last?now()->setTimestamp($last)->format('d.m.Y H:i:s'):'—' }}</small>
</div>
<div id="health" class="box"><h3>Состояние системы</h3><div class="grid3">
@foreach($components as $title=>[$state,$hint])
<div class="tile"><div class="row"><b>@if($title==='MAX Bot API')<a href="{{ route('max-bot.edit') }}">MAX Bot API ↗</a>@elseif($title==='Dahua CGI')<a href="#sources">Dahua CGI ↗</a>@else{{ $title }}@endif</b><span class="{{ $state }}">● {{ $states[$state] }}</span></div><small>{{ $hint }}</small></div>
@endforeach
</div></div>
<div class="box" id="sources"><h3><a href="{{ \App\Filament\Pages\Subscriptions::getUrl() }}">Подписки Dahua ↗</a></h3>
@if(!$sources)<span class="muted">Источники CGI не настроены</span>@else
<div class="scroll"><table><thead><tr>@foreach(['Камера / устройство','Канал','Аналитика','Режим','Соединение','Heartbeat','Событие','Принято','Переподкл.','Ошибки','Причина'] as $head)<th>{{ $head }}</th>@endforeach</tr></thead>
<tbody>@foreach($sources as $s)
<tr><td><a href="{{ $cameraUrl($s['id']) }}">{{ $s['camera'] }} ↗</a><br><small>{{ $s['device'] }}</small></td>
<td>{{ $s['channel'] }}</td><td>{{ $s['origin'] }}</td><td>{{ ['active'=>'Активен','disabled'=>'Отключён','diagnostic'=>'Диагностика'][$s['mode']] }}</td>
<td class="{{ $s['state'] }}">{{ $states[$s['state']] }}</td>
<td>{{ $s['heartbeat']?now()->setTimestamp($s['heartbeat'])->format('d.m H:i:s'):'—' }}</td>
<td>{{ $s['event']??'—' }}</td><td>{{ $s['accepted'] }}</td><td>{{ $s['reconnect'] }}</td><td>{{ $s['errors'] }}</td><td>{{ $s['error']??'—' }}</td></tr>
@endforeach</tbody></table></div>
<small>Счётчики последнего запуска · горизонтальная прокрутка для всех столбцов</small>@endif</div>
<div class="row" id="history"><h3>Динамика</h3><small>{{ config('app.timezone') }} · срез {{ $asOf }}</small>
<select wire:model.live="period" aria-label="Период">@foreach(\App\Services\OperatorMonitor::PERIODS as $key=>$name)<option value="{{ $key }}">{{ $name }}</option>@endforeach</select></div>
<div class="pair">
@foreach(['events'=>'События','sent'=>'Доставлено / ошибки','lag'=>'До подтверждения MAX, с'] as $key=>$title)
@php
$keys=$key==='sent'?['sent','failed']:[$key];
$peak=max(array_map(fn($k)=>max(array_column($series,$k)),$keys));
@endphp
<div class="box"><div class="row"><h3>{{ $title }}</h3><small>Пик {{ $peak??'—' }}</small></div>
@if($peak===null||(!$peak&&$key!=='lag'))<div class="muted">Нет данных за период</div>@else
<div class="bars">@foreach($series as $point)
@php($tip=$point['time'].' · '.implode(' / ',array_map(fn($k)=>$point[$k]??'—',$keys)))
<div title="{{ $tip }}" aria-label="{{ $tip }}" tabindex="0">@foreach($keys as $k)<i style="min-height:{{ ($point[$k]??0)>0?2:0 }}px;height:{{ 100*($point[$k]??0)/max($peak,0.1) }}%;background:var({{ $k==='failed'?'--bad':'--accent' }})"></i>@endforeach</div>
@endforeach</div>
<div class="row muted"><span>{{ $series[0]['time'] }}</span><span>{{ last($series)['time'] }}</span></div>
@endif
@if($key==='lag')<small>Среднее от регистрации события до подтверждения</small>@elseif($key==='sent')<small>По регистрации события · ошибки выделены красным</small>@endif
</div>
@endforeach
<div class="box"><h3>События по камерам · топ-6</h3>
@forelse($top as $cam)<a class="row" href="{{ $cameraUrl($cam['camera_id']) }}"><span>{{ $cam['name'] }}</span><b>{{ $cam['n'] }}</b></a><div class="bar" style="width:{{ 100*$cam['n']/$top[0]['n'] }}%"></div>
@empty<span class="muted">Нет событий с привязкой к камере</span>@endforelse
</div></div>
@endif
</div>
</x-filament-widgets::widget>
