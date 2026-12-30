<style>
.dh {--paper:#fff;--line:#e4e4e7;--sub:#666670;--soft:#f4f4f5;--accent:#b45309;--tint:#fff4df;--ink:#202025;color:var(--ink);font-size:14px;line-height:1.5;width:100%;margin:auto}
.dark .dh {--paper:#202024;--line:#39393f;--sub:#b1b1bc;--soft:#2c2c32;--accent:#ffbc5f;--tint:#44301e;--ink:#fafafa}
.dh [x-cloak]{display:none!important}
.dh svg {width:19px;height:19px;flex-shrink:0}
.dh h1 {font-size:clamp(23px,2.1vw,30px);letter-spacing:-.034em;font-weight:700;line-height:1.24;text-wrap:balance}
.dh button:not(:disabled),.dh summary {cursor:pointer}
.dh-box {max-width:510px;margin:clamp(8px,5vh,60px) auto;padding:36px 40px 28px;background:var(--paper);border:1px solid var(--line);border-radius:22px;box-shadow:0 6px 24px #12152006}
.dh-mark {background:var(--tint);color:var(--accent);border-radius:16px;width:54px;height:54px;display:grid;place-items:center;margin-bottom:22px}
.dh-mark svg {width:29px;height:29px}
.dh-muted,.dh-later,.dh-back,.dh summary {color:var(--sub)}
.dh p {margin-top:8px}
.dh form,.dh-success .dh-primary {margin-top:26px}
.dh fieldset {min-width:0;border:0;display:grid;gap:18px}
.dh label {display:block;flex:1;font-weight:550;min-width:0;text-align:left}
.dh label input,.dh select {display:block;margin-top:6px;border:1px solid var(--line);border-radius:11px;width:100%;background-color:var(--paper);font:inherit;font-weight:400;padding:11px 13px;color:inherit;line-height:22px}
.dh input::placeholder {color:var(--sub);opacity:.79}
.dh :is(input, select):focus,.dh button:focus-visible {outline:2px solid var(--accent);outline-offset:1px;box-shadow:none}
.dh .dh-pass {position:relative;display:block}
.dh .dh-pass input {padding-right:44px}
.dh-pass button {position:absolute;inset:0 0 0 auto;display:grid;place-items:center;width:44px;color:var(--sub)}
.dh-row,.dh-bar,.dh-bottom>div,.dh-edit,.dh-back,.dh summary,.dh-links,.dh-info,.dh-primary {display:flex;align-items:center;gap:9px}
.dh summary {font-weight:500;list-style:none;padding:4px 0}
.dh summary::-webkit-details-marker{display:none}
.dh summary svg {width:16px}
.dh [open] summary svg {transform:rotate(180deg)}
.dh-row {margin-top:12px;gap:14px}
.dh-primary {justify-content:center;padding:12px 21px;min-height:46px;color:white;background:#b45309;border-radius:12px;font-weight:600;transition:background .16s}
.dark .dh-primary {background:#fbb040;color:#261504}
.dh-primary:hover:not(:disabled) {filter:brightness(.93)}
.dh-primary:disabled,.dh-link:disabled {opacity:.55}
.dh-box .dh-primary {width:100%;margin-top:23px}
.dh-later {display:block;margin-top:18px;text-align:center;padding:4px}
.dh-link {color:var(--accent);font-weight:550}
.dh-later:hover,.dh-link:hover:not(:disabled),.dh-back:hover {text-decoration:underline}
.dh .dh-err {color:#dc2626;margin:13px 0}
.dark .dh .dh-err {color:#fca5a5}
.dh-back {margin-bottom:16px;gap:4px}
.dh-bar,.dh-bottom>div {justify-content:space-between;flex-wrap:wrap;gap:14px}
.dh-bar {margin:14px 0 22px}
.dh-links,.dh-info {gap:18px;flex-wrap:wrap}
.dh-info {gap:12px;min-width:0}
.dh-grid {display:grid;grid-template-columns:repeat(auto-fill,minmax(min(270px,100%),1fr));gap:18px}
.dh-tile {overflow:hidden;min-width:0;border-radius:16px;box-shadow:0 0 0 1px var(--line);background:var(--paper)}
.dh-selected {box-shadow:0 0 0 2px var(--accent)}
.dh-photo {display:block;aspect-ratio:16/9;width:100%;position:relative;background:var(--soft);overflow:hidden}
.dh-photo:focus-visible {outline-offset:-3px!important}
.dh-photo img {width:100%;height:100%;object-fit:cover}
.dh-placeholder {display:flex;gap:8px;align-items:center;justify-content:center;flex-direction:column;color:var(--sub);position:absolute;inset:0}
.dh-placeholder svg {width:26px;height:26px}
.dh-tick {position:absolute;right:12px;top:12px;background:#1515154d;color:white;border:2px solid white;box-shadow:0 1px 5px #0004;border-radius:8px;width:25px;height:25px;display:grid;place-items:center}
.dh-selected .dh-tick {background:#b45309}
.dh-caption {padding:10px 15px 13px}
.dh-caption .dh-muted {font-size:13px}
.dh-edit {min-width:0;max-width:100%;gap:3px}
.dh-edit input {background:none;color:inherit;padding:2px 0;border:none;min-width:0;width:100%;font-size:15px;font-weight:600;text-overflow:ellipsis}
.dh-edit button {color:var(--sub);display:grid;place-items:center;width:32px;height:32px}
.dh-edit svg {width:16px}
.dh-more {text-align:center;margin:25px auto}
.dh-bottom {background:var(--paper);padding:14px 18px;border:1px solid var(--line);border-radius:16px;position:sticky;bottom:14px;margin:22px 0 4px;box-shadow:0 5px 25px #0001;z-index:2}
.dh-bottom .dh-primary {margin-left:auto}
.dh-success {text-align:center;margin-top:10vh}
.dh-success .dh-mark {margin-inline:auto}
.dh-success label {margin-top:20px}
.dh-total {font-size:17px}
.dh-single .dh-grid {display:block;margin-top:22px}
.dh-single .dh-bottom {position:static;padding:0;border:0;box-shadow:none;margin:0}
.dh-single .dh-caption input {font-size:17px}
@media(max-width:680px){
.dh-box {margin-top:0;padding:24px 18px 20px;border-radius:18px}
.dh .dh-info {gap:4px;flex-direction:column;align-items:flex-start}
.dh-grid {gap:16px}
.dh .dh-bottom>div {flex-direction:column-reverse;gap:9px}
.dh-bottom {bottom:6px;padding:11px}
.dh-bottom .dh-primary {width:100%}
.dh label input,.dh select,.dh-edit input {font-size:16px}
.dh-single .dh-primary {margin-top:12px}
.dh-links {width:100%;justify-content:space-between}
}

.dh-people {max-width:560px}
.dh-people .dh-bar {margin:20px 0 8px}
.dh-people label {margin-top:14px}
.dh-people .dh-option {display:flex;align-items:center;gap:14px;margin:0;padding:13px 10px;cursor:pointer;border-bottom:1px solid var(--line);overflow-wrap:anywhere}
.dh-contacts {max-height:30vh;overflow:auto}
.dh-option:hover {background:var(--soft)}
.dh .dh-option input {width:19px;height:19px;flex-shrink:0;accent-color:var(--accent);margin:0;padding:0}
.dh-people dialog {margin:auto;color:inherit;width:min(460px,94vw)}
.dh-people dialog::backdrop {background:#08090b80}
.dh-people h2 {font-size:21px;font-weight:600}
.dh-extra {display:block;text-align:left;color:var(--sub);margin-top:22px}
.dh-people details {margin-top:14px}
.dh-people .dh-later {margin-inline:auto}
.dh-choice a {display:flex;align-items:center;gap:12px;padding:16px 0;border-bottom:1px solid var(--line);font-size:16px}
.dh-choice a:hover {color:var(--accent)}
.dh-choice p {margin-top:24px}
.dh-success {overflow-wrap:anywhere}
</style>
