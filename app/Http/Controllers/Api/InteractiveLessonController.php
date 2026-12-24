<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;

/**
 * The interactive lesson player for lessons the Course Builder agent writes.
 *
 * One self-contained page (no external script, font or image) built from the lesson's own saved text and the course's real
 * competency mapping: a slide lesson, a checklist of the key points, and the course's resources. It is opened inside the
 * learner's My Learning page, so the link carries a signature (the route is `signed`) instead of a login: it can only show the
 * one lesson it was made for, read-only, and every value is escaped.
 */
class InteractiveLessonController extends Controller
{
    public function show(int $id): Response
    {
        $row = DB::table('content_master')->where('id', $id)->whereNull('deleted_at')->first();
        abort_if($row === null, 404);

        $course = DB::table('sub_std_map')->where('id', $row->subject_id)->where('sub_institute_id', $row->sub_institute_id)->first();
        $chapter = DB::table('chapter_master')->where('id', $row->chapter_id)->first();
        $competencies = [];
        try {
            $competencies = DB::table('course_competency_map as m')->join('competency as c', 'c.id', '=', 'm.competency_id')
                ->where('m.course_id', $row->subject_id)->where('m.sub_institute_id', $row->sub_institute_id)->whereNull('c.deleted_at')
                ->orderByDesc('m.is_primary')->limit(10)->pluck('c.name')->map(static fn ($n) => (string) $n)->all();
        } catch (\Throwable) {
            $competencies = [];
        }

        $html = self::page(
            (string) ($course->display_name ?? 'Course'),
            (string) ($chapter->chapter_name ?? ''),
            (string) $row->title,
            self::parse((string) $row->description),
            $competencies,
            (int) $row->id
        );

        return response($html, 200, ['Content-Type' => 'text/html; charset=UTF-8', 'X-Content-Type-Options' => 'nosniff', 'Referrer-Policy' => 'no-referrer']);
    }

    /**
     * The writer's text is "intro, Key points:, - lines, Example:, Summary:". Anything that does not parse is shown as one slide.
     *
     * @return array{intro:string,points:array<int,string>,example:string,summary:string}
     */
    public static function parse(string $text): array
    {
        $text = trim(str_replace("\r", '', $text));
        $out = ['intro' => '', 'points' => [], 'example' => '', 'summary' => ''];
        $parts = preg_split('/^\s*(Key points|Example|Summary)\s*:\s*/mi', $text, -1, PREG_SPLIT_DELIM_CAPTURE | PREG_SPLIT_NO_EMPTY) ?: [];
        $out['intro'] = trim((string) array_shift($parts));
        if (preg_match('/^(key points|example|summary)$/i', $out['intro'])) {   // text began with a label
            array_unshift($parts, $out['intro']);
            $out['intro'] = '';
        }
        for ($i = 0; $i + 1 < count($parts); $i += 2) {
            $label = strtolower(trim($parts[$i]));
            $body = trim($parts[$i + 1]);
            if ($label === 'key points') {
                $out['points'] = array_values(array_filter(array_map(static fn ($l) => trim(preg_replace('/^[-*•]\s*/u', '', trim($l)) ?? ''), explode("\n", $body)), static fn ($l) => $l !== ''));
            } elseif ($label === 'example') {
                $out['example'] = $body;
            } elseif ($label === 'summary') {
                $out['summary'] = $body;
            }
        }

        return $out;
    }

    /** @param array{intro:string,points:array<int,string>,example:string,summary:string} $l @param array<int,string> $competencies */
    public static function page(string $course, string $module, string $lesson, array $l, array $competencies, int $id): string
    {
        $e = static fn ($v) => htmlspecialchars((string) $v, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $para = static fn (string $t) => implode('', array_map(static fn ($p) => '<p>' . htmlspecialchars($p, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . '</p>', array_filter(array_map('trim', preg_split('/\n{1,}/', $t) ?: []))));

        $slides = [];
        $slides[] = '<div class="hero"><i class="c1"></i><i class="c2"></i><i class="c3"></i><div class="tag">' . $e($module !== '' ? $module : 'Course') . ' <span>Interactive lesson</span></div><h1>' . $e($lesson) . '</h1><p class="sub">' . $e($course) . '</p><button class="cta" data-next>Start lesson &rarr;</button></div>';
        if ($l['intro'] !== '') {
            $slides[] = '<div class="ttlrow"><svg viewBox="0 0 48 48" width="44" height="44"><rect x="8" y="6" width="32" height="36" rx="5" fill="#e8ebff"/><path d="M15 16h18M15 23h18M15 30h11" stroke="#4f46e5" stroke-width="3" stroke-linecap="round"/></svg><h2>Introduction</h2></div><div class="card">' . $para($l['intro']) . '</div>';
        }
        if ($l['points'] !== []) {
            $items = '';
            foreach ($l['points'] as $i => $p) {
                $items .= '<li class="pt" data-reveal><span class="n">' . ($i + 1) . '</span><span>' . $e($p) . '</span></li>';
            }
            $slides[] = '<div class="ttlrow"><svg viewBox="0 0 48 48" width="44" height="44"><circle cx="24" cy="24" r="19" fill="#e8ebff"/><path d="M15 25l6 6 12-14" fill="none" stroke="#4f46e5" stroke-width="4" stroke-linecap="round" stroke-linejoin="round"/></svg><h2>Key points</h2></div><p class="hint">Click each point to reveal it.</p><ol class="points">' . $items . '</ol>';
        }
        if ($l['example'] !== '') {
            $slides[] = '<div class="ttlrow"><svg viewBox="0 0 48 48" width="44" height="44"><circle cx="24" cy="20" r="12" fill="#fff3c4"/><path d="M19 34h10M20 39h8" stroke="#f59e0b" stroke-width="3" stroke-linecap="round"/><path d="M24 12v6" stroke="#f59e0b" stroke-width="3" stroke-linecap="round"/></svg><h2>Example</h2></div><div class="card ex">' . $para($l['example']) . '</div>';
        }
        if ($l['summary'] !== '') {
            $slides[] = '<div class="ttlrow"><svg viewBox="0 0 48 48" width="44" height="44"><path d="M12 8v34" stroke="#4f46e5" stroke-width="3" stroke-linecap="round"/><path d="M12 10h24l-6 8 6 8H12z" fill="#4f46e5"/></svg><h2>Summary</h2></div><div class="card">' . $para($l['summary']) . '</div>';
        }
        if (count($slides) === 1) {
            $slides[] = '<h2>' . $e($lesson) . '</h2><div class="card"><p>This lesson has no written text yet.</p></div>';
        }
        $slideHtml = '';
        $outline = '';
        foreach ($slides as $i => $s) {
            $slideHtml .= '<section class="slide' . ($i === 0 ? ' on' : '') . '">' . $s . '</section>';
            $title = $i === 0 ? 'Welcome' : trim(strip_tags(explode('</h2>', $s)[0]));
            $outline .= '<button data-go="' . $i . '">' . ($i + 1) . '. ' . $e($title) . '</button>';
        }

        $check = '';
        foreach ($l['points'] as $i => $p) {
            $check .= '<label class="chk"><input type="checkbox" data-k="' . $i . '"> <span>' . $e($p) . '</span></label>';
        }
        $check = $check !== '' ? $check : '<p>No checklist for this lesson.</p>';
        $res = '<h3>This course develops</h3>' . ($competencies !== [] ? '<ul>' . implode('', array_map(static fn ($c) => '<li>' . htmlspecialchars($c, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . '</li>', $competencies)) . '</ul>' : '<p>Not mapped to a competency yet.</p>')
            . ($l['summary'] !== '' ? '<h3>Remember</h3>' . $para($l['summary']) : '');

        return '<!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>' . $e($lesson) . '</title><style>'
            . '*{box-sizing:border-box}body{margin:0;font-family:system-ui,-apple-system,"Segoe UI",Roboto,"Noto Sans","Noto Sans Gujarati","Noto Sans Devanagari",sans-serif;background:#f4f6fb;color:#1b2440}'
            . '.top{background:#2a2f9e;color:#fff;display:flex;flex-wrap:wrap;gap:12px;align-items:center;padding:12px 18px}.ttl{display:flex;flex-direction:column}.top b{font-size:16px}.ttl small{opacity:.8;font-size:12px}.tabs{display:flex;gap:8px;margin-left:12px}.tabs em{font-style:normal;display:inline-grid;place-items:center;width:20px;height:20px;border-radius:50%;background:rgba(255,255,255,.25);margin-right:7px;font-size:11px}.tabs .on em{background:#2a2f9e;color:#fff}.right{margin-left:auto;display:flex;gap:10px;align-items:center;font-size:13px}.right button{border:1px solid #fff6;background:none;color:#fff;border-radius:8px;padding:6px 12px;cursor:pointer}.sub2{display:flex;justify-content:space-between;background:#fff;padding:12px 18px;font-size:14px;color:#334}.ttlrow{display:flex;align-items:center;gap:12px;margin-bottom:6px}.ttlrow h2{margin:0}'
            . '.tabs button{border:0;border-radius:999px;padding:8px 16px 8px 10px;background:rgba(255,255,255,.16);color:#fff;cursor:pointer;font-size:13px;display:flex;align-items:center}.tabs button.on{background:#fff;color:#2a2f9e;font-weight:600}'
            . '.bar{height:4px;background:#dfe3f4}.bar i{display:block;height:4px;width:0;background:#4f46e5;transition:width .3s}'
            . '.stage{max-width:880px;margin:18px auto;padding:0 16px;min-height:60vh}.pane{display:none}.pane.on{display:block}.slide{display:none;animation:f .25s}.slide.on{display:block}@keyframes f{from{opacity:0;transform:translateY(6px)}to{opacity:1}}'
            . '.hero{position:relative;overflow:hidden;background:linear-gradient(135deg,#0f1b5c,#1e3a9c 70%);color:#fff;border-radius:16px;padding:64px 44px;min-height:420px;display:flex;flex-direction:column;justify-content:center;align-items:flex-start}.hero i{position:absolute;border-radius:50%;background:rgba(255,255,255,.1)}.c1{width:150px;height:150px;top:-30px;right:60px}.c2{width:90px;height:90px;top:130px;right:-20px}.c3{width:170px;height:170px;bottom:-60px;left:-40px}.hero>*:not(i){position:relative}.hero .tag{font-size:12px;opacity:.85}.hero .tag span{margin-left:8px;border-left:1px solid #fff6;padding-left:8px}.hero h1{font-size:40px;line-height:1.15;margin:18px 0 10px}.hero .sub{opacity:.85;max-width:520px}'
            . '.cta{margin-top:18px;border:0;border-radius:999px;background:#fff;color:#27309a;font-weight:700;padding:11px 20px;cursor:pointer}'
            . 'h2{font-size:24px;margin:6px 0 12px}.card{background:#fff;border:1px solid #e1e5f2;border-radius:14px;padding:20px 22px;line-height:1.75;font-size:16px}.card p{margin:0 0 10px}.ex{border-left:5px solid #4f46e5}'
            . '.hint{color:#667;font-size:13px;margin:0 0 10px}.points{list-style:none;padding:0;margin:0;display:grid;gap:10px}.pt{display:flex;gap:12px;align-items:flex-start;background:#fff;border:1px solid #e1e5f2;border-radius:12px;padding:14px 16px;cursor:pointer;line-height:1.6}'
            . '.pt .n{flex:none;width:26px;height:26px;border-radius:50%;background:#4f46e5;color:#fff;display:grid;place-items:center;font-size:13px}.pt:not(.shown) span:last-child{filter:blur(7px);user-select:none}'
            . '.nav{display:flex;align-items:center;justify-content:space-between;gap:10px;max-width:880px;margin:0 auto 20px;padding:0 16px}.nav button{border:1px solid #cfd5ea;background:#fff;border-radius:10px;padding:10px 18px;font-size:14px;cursor:pointer}.nav .pri{background:#4f46e5;color:#fff;border-color:#4f46e5}.nav button:disabled{opacity:.4;cursor:default}'
            . '.nav small{color:#667}.out{position:relative}.menu{display:none;position:absolute;right:0;bottom:46px;background:#fff;border:1px solid #cfd5ea;border-radius:10px;padding:6px;min-width:220px;z-index:5}.menu.on{display:block}.menu button{display:block;width:100%;text-align:left;border:0;background:none;padding:8px 10px}'
            . '.chk{display:flex;gap:10px;background:#fff;border:1px solid #e1e5f2;border-radius:12px;padding:12px 14px;margin-bottom:8px;line-height:1.6}h3{margin:16px 0 8px}'
            . '</style></head><body>'
            . '<div class="top"><div class="ttl"><b>' . $e($course) . '</b><small>About ' . $e(max(5, (int) round((str_word_count(implode(' ', array_merge([$l['intro'], $l['example'], $l['summary']], $l['points']))) + 60) / 60) * 5)) . ' minutes</small></div>'
            . '<div class="tabs"><button class="on" data-tab="0"><em>1</em>Interactive lesson</button><button data-tab="1"><em>2</em>Checklist</button><button data-tab="2"><em>3</em>Resources</button></div>'
            . '<div class="right"><span id="pct">0% complete</span><button id="fs">Full screen</button></div></div>'
            . '<div class="sub2"><span>' . $e($lesson) . '</span><span id="pos"></span></div>'
            . '<div class="bar"><i id="bar"></i></div>'
            . '<div class="stage"><div class="pane on" id="p0">' . $slideHtml . '</div><div class="pane" id="p1"><h2>Checklist</h2><p class="hint">Tick each point when you have understood it.</p>' . $check . '</div><div class="pane" id="p2"><h2>Resources</h2>' . $res . '</div></div>'
            . '<div class="nav" id="nav"><button id="prev" disabled>&larr; Previous</button><span class="out"><button id="ol">Outline</button><div class="menu" id="menu">' . $outline . '</div></span><small id="pct2"></small><button class="pri" id="next" data-next>Continue &rarr;</button></div>'
            . '<script>(function(){var K="gtg-il-' . $id . '",S=[].slice.call(document.querySelectorAll(".slide")),i=0,n=S.length,done=0;'
            . 'function q(s){return document.querySelector(s)}function show(k){i=Math.max(0,Math.min(n-1,k));S.forEach(function(s,x){s.classList.toggle("on",x===i)});q("#prev").disabled=i===0;q("#next").disabled=i===n-1;q("#pos").textContent="Slide "+(i+1)+" of "+n;'
            . 'done=Math.max(done,i);var p=Math.round(done/(n-1)*100);q("#pct").textContent=p+"% complete";q("#bar").style.width=p+"%";try{localStorage.setItem(K,JSON.stringify({d:done}))}catch(e){}'
            . 'if(p===100){try{parent.postMessage({type:"gtg-interactive-lesson",lesson:' . $id . ',percent:100},"*")}catch(e){}}}'
            . 'try{var s=JSON.parse(localStorage.getItem(K)||"{}");done=s.d||0}catch(e){}'
            . 'document.addEventListener("click",function(ev){var t=ev.target;if(t.closest("[data-next]")){show(i+1)}var g=t.closest("[data-go]");if(g){show(+g.getAttribute("data-go"));q("#menu").classList.remove("on")}'
            . 'var r=t.closest("[data-reveal]");if(r)r.classList.add("shown");var tb=t.closest("[data-tab]");if(tb){[].forEach.call(document.querySelectorAll(".tabs button"),function(b){b.classList.toggle("on",b===tb)});[].forEach.call(document.querySelectorAll(".pane"),function(p,x){p.classList.toggle("on",x===+tb.getAttribute("data-tab"))});q("#nav").style.display=tb.getAttribute("data-tab")==="0"?"flex":"none"}'
            . 'if(t.id==="ol")q("#menu").classList.toggle("on");if(t.id==="fs"){var d=document.documentElement;if(document.fullscreenElement)document.exitFullscreen();else if(d.requestFullscreen)d.requestFullscreen()}});q("#prev").onclick=function(){show(i-1)};'
            . '[].forEach.call(document.querySelectorAll("[data-k]"),function(c){var key=K+"-c"+c.getAttribute("data-k");try{c.checked=localStorage.getItem(key)==="1"}catch(e){}c.onchange=function(){try{localStorage.setItem(key,c.checked?"1":"0")}catch(e){}}});'
            . 'show(0)})();</script></body></html>';
    }
}
