<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Jobs\BuildRezaiSite;
use App\Jobs\PlanRezaiSite;
use App\Models\HostedSite;
use App\Models\RezaiProject;
use App\Services\Hosting\Hosting;
use App\Services\Rezai\SiteBuilder;
use App\Services\Rezai\Forms;
use App\Services\Rezai\Llm;
use App\Services\Rezai\Pictures;
use App\Services\Rezai\RezaiProblem;
use App\Services\Rezai\Sections;
use App\Services\Rezai\VisualEdit;
use App\Services\Rezai\Projects;
use App\Models\RezaiPlan;
use App\Models\RezaiProfile;
use App\Services\Rezai\Credits;
use App\Services\Rezai\Design;
use App\Services\Rezai\Theme;
use App\Services\Rezai\Documents;
use App\Services\Rezai\Photos;
use Illuminate\Http\UploadedFile;
use App\Services\Rezai\OldSite;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

/** Rezlify AI: the websites a person makes by describing them. */
class RezaiController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $user = $request->user()->id;

        return response()->json(['data' => [
            'projects' => RezaiProject::query()->with('site')->where('user_id', $user)->latest('updated_at')->get()->map->present()->all(),
            'left_today' => Projects::left($user),
            'paid_left' => Credits::paidLeft($user),
            'costs' => ['new' => Credits::costNew(), 'change' => Credits::costChange()],
            'offer' => Credits::offer(),
            'free_returns' => Credits::freeReturns($user),
            'plan' => RezaiPlan::query()->where('user_id', $user)->first()?->present(),
            'domain' => config('hosting.domain'),
        ]]);
    }

    public function show(Request $request, string $id): JsonResponse
    {
        return $this->answer($this->mine($request, $id));
    }

    /** GET /api/me/rezai/{id}/code: the files of the version on show, for the Code view. */
    public function code(Request $request, string $id): JsonResponse
    {
        $project = $this->mine($request, $id);
        $files = $project->version > 0 ? SiteBuilder::open($project->folder($project->version)) : [];
        // Pages first, the home page before the others.
        uksort($files, fn ($a, $b) => [! str_ends_with($a, '.html'), $a !== 'index.html', $a] <=> [! str_ends_with($b, '.html'), $b !== 'index.html', $b]);

        return response()->json(['data' => array_map(fn ($path, $text) => ['path' => $path, 'text' => mb_scrub(substr($text, 0, 200_000))], array_keys($files), array_values($files))]);
    }

    /** POST /api/me/rezai/pictures (multipart: photo): a picture to use with the next request. */
    public function picture(Request $request): JsonResponse
    {
        $request->validate(
            ['photo' => ['required', 'file', 'image', 'mimes:jpg,jpeg,png,webp', 'max:8192']],
            ['photo.max' => 'The picture must be 8MB or smaller.', 'photo.image' => 'Choose a picture (JPG, PNG or WebP).', 'photo.mimes' => 'Choose a picture (JPG, PNG or WebP).'],
        );
        try {
            $id = Pictures::keep($request->user()->id, $request->file('photo'));
        } catch (RezaiProblem $e) {
            throw ValidationException::withMessages(['photo' => $e->getMessage()]);
        }

        return response()->json(['data' => ['id' => $id]], 201);
    }

    /** POST /api/me/rezai/documents (multipart: document): a PDF or Word file to read for the next request. */
    public function document(Request $request): JsonResponse
    {
        $request->validate(
            ['document' => ['required', 'file', 'max:'.Documents::MAX_KB]],
            ['document.max' => 'The file must be 4MB or smaller.', 'document.required' => 'Choose a PDF or Word file.'],
        );
        try {
            $id = Documents::keep($request->user()->id, $request->file('document'));
        } catch (RezaiProblem $e) {
            throw ValidationException::withMessages(['document' => $e->getMessage()]);
        }

        return response()->json(['data' => ['id' => $id]], 201);
    }

    /** POST /api/me/rezai/import {url}: the words of their present website, to build the new one from. */
    public function import(Request $request): JsonResponse
    {
        $data = $request->validate(['url' => ['required', 'string', 'max:300']], ['url.required' => 'Type the address of your website.']);
        @set_time_limit(60);
        try {
            $found = OldSite::read($data['url']);
        } catch (RezaiProblem $e) {
            throw ValidationException::withMessages(['url' => $e->getMessage()]);
        }

        return response()->json(['data' => ['id' => Documents::write($request->user()->id, $found['words']), 'name' => $found['host']]], 201);
    }

    /** @return list<array{role: string, id: string}> the pictures sent with a request, all of them this person's */
    private function pictures(Request $request): array
    {
        $data = $request->validate([
            'photos' => ['sometimes', 'array', 'max:'.Pictures::MAX_PHOTOS],
            'look' => ['sometimes', 'array', 'max:'.Pictures::MAX_LOOKS],
            'photos.*' => ['string'],
            'look.*' => ['string'],
            'documents' => ['sometimes', 'array', 'max:'.Documents::MAX],
            'documents.*' => ['string'],
            'business' => ['sometimes', 'boolean'],
        ]);
        $all = [];
        foreach ($data['documents'] ?? [] as $id) {
            $path = Documents::find($request->user()->id, $id);
            if ($path === null) {
                throw ValidationException::withMessages(['request' => 'A file you added is no longer there. Remove it and add it again.']);
            }
            $web = file_get_contents($path, false, null, 0, strlen(OldSite::MARK)) === OldSite::MARK;
            $all[] = ['role' => 'doc', 'id' => $id] + ($web ? ['web' => true] : []);
        }
        if ($data['business'] ?? false) {
            $words = RezaiProfile::query()->where('user_id', $request->user()->id)->first()?->businessText() ?? '';
            if ($words === '') {
                throw ValidationException::withMessages(['request' => 'Save your business details first.']);
            }
            $all[] = ['role' => 'business', 'id' => Documents::write($request->user()->id, $words)];
        }
        foreach (['photos' => 'photo', 'look' => 'look'] as $key => $role) {
            foreach ($data[$key] ?? [] as $id) {
                if (Pictures::find($request->user()->id, $id) === null) {
                    throw ValidationException::withMessages(['request' => 'A picture you added is no longer there. Remove it and add it again.']);
                }
                $all[] = ['role' => $role, 'id' => $id];
            }
        }

        return $all;
    }

    /** What the chat shows under a request that came with pictures. */
    private static function withNote(string $request, array $pictures): string
    {
        $count = array_count_values(array_column($pictures, 'role'));
        $parts = [];
        if ($n = $count['photo'] ?? 0) {
            $parts[] = $n.($n === 1 ? ' photo' : ' photos');
        }
        if ($n = $count['look'] ?? 0) {
            $parts[] = $n === 1 ? 'a look to copy' : $n.' looks to copy';
        }
        $sites = count(array_filter($pictures, fn (array $p) => ! empty($p['web'])));
        if ($n = ($count['doc'] ?? 0) - $sites) {
            $parts[] = $n === 1 ? '1 file' : $n.' files';
        }
        if ($sites) {
            $parts[] = 'your old website';
        }
        if ($count['business'] ?? 0) {
            $parts[] = 'your business details';
        }

        return $parts ? $request."\n(Added: ".implode(' and ', $parts).')' : $request;
    }

    /** POST /api/me/rezai: a new website. */
    public function store(Request $request): JsonResponse
    {
        $data = $request->validate(['request' => ['required', 'string', 'min:8', 'max:2000']], [
            'request.min' => 'Tell us a little more about the website you want.',
        ]);
        $user = $request->user()->id;
        $pictures = $this->pictures($request);

        if ($request->boolean('plan')) {
            return $this->planNew($user, $data['request'], $pictures);
        }

        $project = $this->oneAtATime($user, function () use ($user, $data, $pictures) {
            if (RezaiProject::query()->where('user_id', $user)->count() >= config('rezai.projects_per_user')) {
                throw ValidationException::withMessages(['request' => 'You have '.config('rezai.projects_per_user').' websites here. Delete one to start another.']);
            }
            $project = new RezaiProject(['user_id' => $user, 'title' => Str::limit(Str::squish($data['request']), 60, '…'), 'preview_token' => Str::random(40)]);
            $this->begin($project, $data['request'], $pictures);

            return $project;
        });
        $this->start($project, $data['request'], $pictures);

        return $this->answer($project, 202);
    }

    /** POST /api/me/rezai/{id}/changes */
    public function change(Request $request, string $id): JsonResponse
    {
        $data = $request->validate(['request' => ['required', 'string', 'min:2', 'max:1000']]);
        $user = $request->user()->id;
        $pictures = $this->pictures($request);

        $before = $this->mine($request, $id);
        if ($request->boolean('plan')) {
            return $this->planChange($request, $id, $data['request'], $pictures);
        }
        // Nothing is built yet, so what they say now is added to the plan they were shown.
        if ($before->version < 1 && $before->pendingPlan() !== null) {
            return $this->buildPlan($request, $id, $data['request'], $pictures);
        }

        $project = $this->oneAtATime($user, function () use ($request, $id, $data, $pictures) {
            $project = $this->mine($request, $id);
            $this->begin($project, $data['request'], $pictures);

            return $project;
        });
        $this->start($project, $data['request'], $pictures);

        return $this->answer($project, 202);
    }

    /** POST /api/me/rezai/{id}/stop */
    public function stop(Request $request, string $id): JsonResponse
    {
        $project = $this->mine($request, $id);
        if ($project->present()['status'] !== 'working') {
            return $this->answer($project);
        }
        if ($project->step === 'plan') {
            Projects::planRefund($project->user_id);
            $message = 'You stopped this. No plan was written.';
            $project->say('ai', $message);
            $project->forceFill(['status' => 'failed', 'step' => null, 'error' => $message])->save();

            return $this->answer($project);
        }
        // Only one still waiting for its turn has cost nothing.
        $waiting = $project->step === 'queued';
        if ($waiting) {
            Projects::giveBack($project);
        }
        $message = 'You stopped this build. Nothing was changed.'.($waiting ? '' : ' Its credits have been used.');
        $project->say('ai', $message);
        $project->forceFill(['status' => 'failed', 'step' => null, 'error' => $message])->save();

        return $this->answer($project);
    }

    /** POST /api/me/rezai/{id}/build: they approve the plan. */
    public function build(Request $request, string $id): JsonResponse
    {
        return $this->buildPlan($request, $id, null, []);
    }

    private function buildPlan(Request $request, string $id, ?string $also, array $pictures): JsonResponse
    {
        $user = $request->user()->id;
        $said = $also ?? 'Build this plan.';

        $all = [];
        $brief = '';
        $project = $this->oneAtATime($user, function () use ($request, $id, $also, $said, $pictures, &$all, &$brief) {
            $project = $this->mine($request, $id);
            $plan = $project->pendingPlan();
            if ($plan === null) {
                throw ValidationException::withMessages(['request' => 'There is no plan waiting to be built.']);
            }
            $all = $this->stillThere($project->user_id, [...($plan['pictures'] ?? []), ...$pictures]);
            $brief = $plan['brief'].($also === null ? '' : "\nAlso: ".$also)."\n\nThe owner approved this plan. Follow it:\n".$plan['text'];
            $this->begin($project, $said, $pictures);

            return $project;
        });
        if (config('rezai.queue')) {
            BuildRezaiSite::dispatch($project->id, $said, $all, $brief)->onConnection('rezai');
        } else {
            BuildRezaiSite::dispatchAfterResponse($project->id, $said, $all, $brief);
        }

        return $this->answer($project, 202);
    }

    private function planNew(string $user, string $asked, array $pictures): JsonResponse
    {
        $project = $this->oneAtATime($user, function () use ($user, $asked, $pictures) {
            if (RezaiProject::query()->where('user_id', $user)->count() >= config('rezai.projects_per_user')) {
                throw ValidationException::withMessages(['request' => 'You have '.config('rezai.projects_per_user').' websites here. Delete one to start another.']);
            }
            $project = new RezaiProject(['user_id' => $user, 'title' => Str::limit(Str::squish($asked), 60, '…'), 'preview_token' => Str::random(40)]);
            $this->beginPlan($project, $asked, $pictures);

            return $project;
        });
        $this->startPlan($project, $asked, $asked, null, $pictures);

        return $this->answer($project, 202);
    }

    private function planChange(Request $request, string $id, string $asked, array $pictures): JsonResponse
    {
        $user = $request->user()->id;
        $project = $this->oneAtATime($user, function () use ($request, $id, $asked, $pictures) {
            $project = $this->mine($request, $id);
            $this->beginPlan($project, $asked, $pictures);

            return $project;
        });
        // Asked while a plan is waiting: that plan is being changed, not a new one started.
        $old = $project->pendingPlan();
        $brief = $old ? $old['brief']."\nAlso: ".$asked : $asked;
        $all = $this->stillThere($user, [...($old['pictures'] ?? []), ...$pictures]);
        $this->startPlan($project, $asked, $brief, $old['text'] ?? null, $all);

        return $this->answer($project, 202);
    }

    private function beginPlan(RezaiProject $project, string $asked, array $pictures): void
    {
        abort_unless(in_array(Str::before((string) config('rezai.model'), ':'), Llm::providers(), true), 503, 'Rezlify AI is not switched on yet.');
        if (Projects::plansLeft($project->user_id) < 1) {
            throw ValidationException::withMessages(['request' => "You have used today's plans. Switch to Build, or come back tomorrow."]);
        }
        $project->say('you', self::withNote($asked, $pictures));
        $project->forceFill(['status' => 'working', 'step' => 'plan', 'pages' => [], 'error' => null])->save();
        $project->touch();
        Projects::planSpend($project->user_id);
    }

    private function startPlan(RezaiProject $project, string $asked, string $brief, ?string $previous, array $pictures): void
    {
        if (config('rezai.queue')) {
            PlanRezaiSite::dispatch($project->id, $asked, $brief, $previous, $pictures)->onConnection('rezai');
        } else {
            PlanRezaiSite::dispatchAfterResponse($project->id, $asked, $brief, $previous, $pictures);
        }
    }

    /** Pictures are cleared after two days; a plan approved later is built without them. */
    private function stillThere(string $user, array $pictures): array
    {
        $kept = array_values(array_filter($pictures, fn (array $p) => Documents::path($user, $p) !== null));
        $latest = collect($kept)->where('role', 'business')->last();

        return array_values(array_filter($kept, fn (array $p) => $p['role'] !== 'business' || $p === $latest));
    }

    /** Goes back one version. */
    /** GET /me/rezai/{id}/sections: the parts of each page, in order. */
    public function sections(Request $request, string $id): JsonResponse
    {
        $project = $this->mine($request, $id);
        $pages = [];
        foreach ($project->sitePages() as $page) {
            $html = File::get($project->folder($project->version).'/'.$page);
            $pages[] = ['page' => $page, 'sections' => array_map(fn (array $s) => ['label' => $s['label']], Sections::of($html))];
        }

        return response()->json(['data' => $pages]);
    }

    /** POST /me/rezai/{id}/sections: moves or removes one by hand. Costs nothing, and Undo puts it back. */
    public function arrange(Request $request, string $id): JsonResponse
    {
        $data = $request->validate([
            'page' => ['required', 'string', 'max:80'],
            'action' => ['required', 'in:up,down,remove'],
            'index' => ['required', 'integer', 'min:0', 'max:200'],
            'was' => ['present', 'nullable', 'string', 'max:200'],
        ]);
        $user = $request->user()->id;

        return Cache::lock('rezai:edit:'.$user, 20)->block(5, function () use ($request, $id, $data) {
            $project = $this->mine($request, $id);
            $this->notBusy($project);
            if (! in_array($data['page'], $project->sitePages(), true)) {
                throw ValidationException::withMessages(['request' => 'That page is not on the website.']);
            }
            $html = File::get($project->folder($project->version).'/'.$data['page']);
            $found = Sections::of($html);
            $n = (int) $data['index'];
            if (! isset($found[$n]) || $found[$n]['label'] !== (string) $data['was']) {
                throw ValidationException::withMessages(['request' => 'The page has changed. Open Sections again.']);
            }
            if ($data['action'] === 'remove') {
                if (count($found) < 2) {
                    throw ValidationException::withMessages(['request' => 'A page needs at least one section.']);
                }
                $changed = Sections::remove($html, $n);
            } else {
                $other = $n + ($data['action'] === 'up' ? -1 : 1);
                if (! isset($found[$other])) {
                    return $this->answer($project);
                }
                $changed = Sections::swap($html, min($n, $other), max($n, $other));
            }
            // Menu links that pointed at a section which is gone go with it.
            $gone = $data['action'] === 'remove' ? $found[$n]['id'] : null;

            $this->byHand($project, function (string $folder) use ($data, $changed, $gone) {
                File::put($folder.'/'.$data['page'], $changed);
                if ($gone !== null) {
                    foreach (File::glob($folder.'/*.html') as $file) {
                        File::put($file, Sections::unlink(File::get($file), $gone, $data['page'], basename($file) === $data['page']));
                    }
                }
            });

            return $this->answer($project);
        });
    }

    public function undo(Request $request, string $id): JsonResponse
    {
        $project = $this->mine($request, $id);
        $this->notBusy($project);
        if (! $project->present()['can_undo']) {
            throw ValidationException::withMessages(['request' => 'There is nothing earlier to go back to.']);
        }
        $project->say('ai', 'I put the website back the way it was before your last change.');
        $project->forceFill(['version' => $project->version - 1, 'status' => 'ready', 'error' => null])->save();

        return $this->answer($project);
    }

    /** GET /api/me/rezai/{id}/picture?name=images/x.jpg: one picture of the website, for the builder to work on. */
    public function sitePicture(Request $request, string $id): JsonResponse
    {
        $project = $this->mine($request, $id);
        $name = (string) $request->query('name');
        abort_unless((bool) preg_match('~^images/[A-Za-z0-9_-]+\.(jpg|png)$~', $name), 404);
        $file = $project->folder($project->version).'/'.$name;
        abort_unless(is_file($file) && filesize($file) <= 3_000_000, 404);
        $type = str_ends_with($name, '.png') ? 'image/png' : 'image/jpeg';

        return response()->json(['data' => ['data' => 'data:'.$type.';base64,'.base64_encode((string) file_get_contents($file))]]);
    }

    /** POST /api/me/rezai/{id}/edit: they changed a word or a picture themselves. It costs no build. */
    public function edit(Request $request, string $id): JsonResponse
    {
        $data = $request->validate([
            'page' => ['required', 'string', 'max:80'],
            'kind' => ['required', 'in:text,image'],
            'index' => ['required', 'integer', 'min:0', 'max:5000'],
            'was' => ['required', 'string', 'max:3000'],
            'text' => ['required_if:kind,text', 'string', 'max:1500'],
            'photo' => ['required_if:kind,image', 'string'],
            'everywhere' => ['sometimes', 'boolean'],
        ], ['text.required_if' => 'Type the new words.']);
        $user = $request->user()->id;

        return Cache::lock('rezai:edit:'.$user, 20)->block(5, function () use ($request, $id, $data, $user) {
            $project = $this->mine($request, $id);
            $this->notBusy($project);
            if (! in_array($data['page'], $project->sitePages(), true)) {
                throw ValidationException::withMessages(['request' => 'That page is not on the website.']);
            }
            $own = null;
            if ($data['kind'] === 'image') {
                $own = Pictures::find($user, $data['photo']);
                if ($own === null || ! preg_match('/\.(jpg|png)$/', $own)) {
                    throw ValidationException::withMessages(['request' => 'That picture is no longer there. Choose it again.']);
                }
            }
            $value = $own === null ? $data['text'] : Pictures::name($own);
            if ($own === null && VisualEdit::plain(htmlspecialchars($value, ENT_NOQUOTES)) === '') {
                throw ValidationException::withMessages(['request' => 'Type the new words.']);
            }

            try {
                $this->rewrite($project, $data, $value, $own);
            } catch (RezaiProblem $e) {
                throw ValidationException::withMessages(['request' => $e->getMessage()]);
            }

            return $this->answerWithKeys($project, $data['page']);
        });
    }

    private function rewrite(RezaiProject $project, array $data, string $value, ?string $own): void
    {
        $image = $data['kind'] === 'image';
        $html = File::get($project->folder($project->version).'/'.$data['page']);
        $changed = $image
            ? VisualEdit::image($html, (int) $data['index'], $data['was'], $value)
            : VisualEdit::text($html, (int) $data['index'], $data['was'], $value);
        if ($changed === null) {
            throw new RezaiProblem('The page has changed since you tapped it. Tap it again.');
        }

        $this->byHand($project, function (string $folder) use ($data, $value, $own, $image, $changed) {
            if ($own !== null) {
                File::ensureDirectoryExists($folder.'/images', 0755);
                File::copy($own, $folder.'/'.$value);
            }
            File::put($folder.'/'.$data['page'], $changed);
            if ($data['everywhere'] ?? false) {
                foreach (File::glob($folder.'/*.html') as $file) {
                    if (basename($file) !== $data['page']) {
                        $other = File::get($file);
                        File::put($file, $image ? VisualEdit::everyImage($other, $data['was'], $value) : VisualEdit::everyText($other, $data['was'], $value));
                    }
                }
            }
        });
    }

    /** POST /api/me/rezai/{id}/design: changes how one part looks or behaves, by hand. Free. */
    public function design(Request $request, string $id): JsonResponse
    {
        $hex = ['sometimes', 'regex:/^#[0-9a-fA-F]{6}$/'];
        $data = $request->validate([
            'page' => ['required', 'string', 'max:80'],
            'action' => ['required', 'in:style,link,alt,hide,show,reset,up,down,duplicate,remove,undo'],
            'el' => ['required_unless:action,undo', 'integer', 'min:0', 'max:5000'],
            'key' => ['required_unless:action,undo', 'string', 'max:8'],
            'all' => ['sometimes', 'boolean'],
            'set' => ['required_if:action,style', 'array:'.implode(',', Design::SETTINGS)],
            'set.color' => $hex,
            'set.background' => $hex,
            'set.size' => ['sometimes', 'integer', 'min:10', 'max:96'],
            'set.weight' => ['sometimes', 'in:400,700'],
            'set.italic' => ['sometimes', 'boolean'],
            'set.align' => ['sometimes', 'in:left,center,right'],
            'set.font' => ['sometimes', 'in:'.implode(',', array_keys(Design::FONTS))],
            'set.radius' => ['sometimes', 'in:0,8,16,999'],
            'set.space' => ['sometimes', 'in:16,48,96'],
            'set.height' => ['sometimes', 'in:auto,200,320,460'],
            'set.focus' => ['sometimes', 'in:top,center,bottom,left,right'],
            'set.dark' => ['sometimes', 'in:0,25,45,65'],
            'set.photo' => ['sometimes', 'string', 'max:26'],
            'link' => ['required_if:action,link', 'array'],
            'link.kind' => ['required_if:action,link', 'in:web,whatsapp,call,email,page,section,map'],
            'link.value' => ['required_if:action,link', 'nullable', 'string', 'max:300'],
            'alt' => ['present_if:action,alt', 'nullable', 'string', 'max:200'],
        ], ['link.value.required_if' => 'Fill in where it should go.', 'set.color.regex' => 'Use a colour code like #0a7a55.', 'set.background.regex' => 'Use a colour code like #0a7a55.']);
        $user = $request->user()->id;

        return Cache::lock('rezai:edit:'.$user, 20)->block(5, function () use ($request, $id, $data, $user) {
            $project = $this->mine($request, $id);
            $this->notBusy($project);
            if (! in_array($data['page'], $project->sitePages(), true)) {
                throw ValidationException::withMessages(['request' => 'That page is not on the website.']);
            }
            try {
                $data['action'] === 'undo' ? $this->stepBack($project) : $this->restyle($project, $data, $user);
            } catch (RezaiProblem $e) {
                throw ValidationException::withMessages(['request' => $e->getMessage()]);
            }

            return $this->answerWithKeys($project, $data['page']);
        });
    }

    private function restyle(RezaiProject $project, array $data, string $user): void
    {
        $folder = $project->folder($project->version);
        $html = File::get($folder.'/'.$data['page']);
        $element = Design::at($html, (int) $data['el'], $data['key']);
        $photo = null;
        $gone = null;

        if (in_array($data['action'], ['up', 'down', 'duplicate', 'remove'], true)) {
            $sections = Sections::of($html);
            $n = array_search($element['start'], array_column($sections, 'start'), true);
            if ($n === false) {
                throw new RezaiProblem('Choose the whole section first.');
            }
            if ($data['action'] === 'duplicate') {
                $changed = Design::duplicate($html, $sections[$n]['start'], $sections[$n]['length']);
            } elseif ($data['action'] === 'remove') {
                if (count($sections) < 2) {
                    throw new RezaiProblem('A page needs at least one section.');
                }
                $changed = Sections::remove($html, $n);
                $gone = $sections[$n]['id'];
            } else {
                $other = $n + ($data['action'] === 'up' ? -1 : 1);
                if (! isset($sections[$other])) {
                    return;
                }
                $changed = Sections::swap($html, min($n, $other), max($n, $other));
            }
        } else {
            $set = $data['set'] ?? [];
            if (isset($set['photo'])) {
                $photo = Pictures::find($user, $set['photo']);
                if ($photo === null || ! preg_match('/\.(jpg|png)$/', $photo)) {
                    throw new RezaiProblem('That picture is no longer there. Choose it again.');
                }
                $set['photo'] = str_repeat('../', substr_count($data['page'], '/')).Pictures::name($photo);
            }
            $change = match ($data['action']) {
                'style' => ['css' => Design::css($set, $element['tag'])],
                'link' => ['href' => $this->href($project, $html, $data['link'])],
                'alt' => ['alt' => (string) ($data['alt'] ?? '')],
                'hide' => ['hidden' => true],
                'show' => ['hidden' => false],
                'reset' => ['reset' => true],
            };
            $changed = Design::apply($html, (int) $data['el'], $change);
            if (($data['link']['kind'] ?? '') === 'section' && $data['action'] === 'link') {
                $changed = Design::anchor($changed, (int) $data['link']['value']);
            }
        }

        $this->byHand($project, function (string $to) use ($data, $changed, $photo, $element, $gone, &$change) {
            if ($photo !== null) {
                File::ensureDirectoryExists($to.'/images', 0755);
                File::copy($photo, $to.'/'.Pictures::name($photo));
            }
            // The same change on everything that looks like this one, across the website.
            if (($data['all'] ?? false) && isset($change)) {
                foreach (File::glob($to.'/*.html') as $file) {
                    $other = basename($file) === $data['page'] ? $changed : File::get($file);
                    File::put($file, Design::applyAlike($other, $element, $change));
                }

                return;
            }
            File::put($to.'/'.$data['page'], $changed);
            if ($gone !== null) {
                foreach (File::glob($to.'/*.html') as $file) {
                    File::put($file, Sections::unlink(File::get($file), $gone, $data['page'], basename($file) === $data['page']));
                }
            }
        });
    }

    /** Where a button goes, made from what they typed. */
    private function href(RezaiProject $project, string $html, array $link): string
    {
        $value = trim((string) $link['value']);
        $digits = preg_replace('/\D/', '', $value);
        // A Nigerian number as it is usually written.
        $full = strlen($digits) === 11 && $digits[0] === '0' ? '234'.substr($digits, 1) : $digits;

        switch ($link['kind']) {
            case 'web':
                $url = preg_match('#^https?://#i', $value) ? $value : 'https://'.$value;
                if (preg_match('/[\s"\'<>]/', $url) || ! filter_var($url, FILTER_VALIDATE_URL) || ! str_contains((string) parse_url($url, PHP_URL_HOST), '.')) {
                    throw new RezaiProblem('That web address does not look right.');
                }

                return $url;
            case 'whatsapp':
            case 'call':
                if (strlen($full) < 10 || strlen($full) > 15) {
                    throw new RezaiProblem('Type the full phone number.');
                }

                return $link['kind'] === 'call' ? 'tel:+'.$full : 'https://wa.me/'.$full;
            case 'email':
                if (! filter_var($value, FILTER_VALIDATE_EMAIL)) {
                    throw new RezaiProblem('That email address does not look right.');
                }

                return 'mailto:'.$value;
            case 'map':
                return 'https://www.google.com/maps/search/?api=1&query='.rawurlencode($value);
            case 'page':
                if (! in_array($value, $project->sitePages(), true)) {
                    throw new RezaiProblem('That page is not on the website.');
                }

                return $value;
            default:
                $section = Sections::of($html)[(int) $value] ?? throw new RezaiProblem('That section is not there any more.');

                return '#'.($section['id'] ?? 'part-'.((int) $value + 1));
        }
    }

    /** Takes back the last change made by hand. */
    /** GET /api/me/rezai/{id}/theme: what can be changed across the whole website. */
    public function theme(Request $request, string $id): JsonResponse
    {
        $project = $this->mine($request, $id);
        abort_unless($project->version > 0, 404);

        return response()->json(['data' => [
            'colours' => Theme::colours($project->folder($project->version)),
            'themes' => collect(Theme::THEMES)->map(fn (array $t, string $id) => ['id' => $id, 'name' => $t['name'], 'colours' => [$t['paper'], $t['ink'], $t['accent']]])->values(),
            'fonts' => collect(Theme::FONTS)->map(fn (array $f, string $id) => ['id' => $id, 'name' => $f['name']])->values(),
        ]]);
    }

    /**
     * GET /me/rezai/{id}/theme/looks?page=: the stylesheets each choice would give, so a tap can show it at once.
     * Nothing on the website changes.
     */
    public function looks(Request $request, string $id): JsonResponse
    {
        $project = $this->mine($request, $id);
        abort_unless($project->version > 0, 404);
        $page = (string) $request->query('page', 'index.html');
        abort_unless(in_array($page, $project->sitePages(), true), 404);

        return response()->json(['data' => Theme::looks($project->folder($project->version), $page)]);
    }

    /** POST /api/me/rezai/{id}/theme: they restyled the whole website. It costs nothing. */
    public function retheme(Request $request, string $id): JsonResponse
    {
        $hex = ['required_if:action,colour', 'regex:/^#[0-9a-fA-F]{6}$/'];
        $ids = [
            'theme' => array_keys(Theme::THEMES), 'font' => array_keys(Theme::FONTS),
            'corners' => array_keys(Theme::CORNERS), 'spacing' => array_keys(Theme::SPACING),
        ];
        $data = $request->validate([
            'action' => ['required', 'in:theme,font,corners,spacing,colour'],
            'value' => ['required_unless:action,colour', 'string', 'in:'.implode(',', $ids[$request->input('action')] ?? [''])],
            'from' => $hex,
            'to' => $hex,
        ]);
        $user = $request->user()->id;

        return Cache::lock('rezai:edit:'.$user, 20)->block(5, function () use ($request, $id, $data, $user) {
            $project = $this->mine($request, $id);
            $this->notBusy($project);
            abort_unless($project->version > 0, 404);
            try {
                $this->byHand($project, fn (string $folder) => match ($data['action']) {
                    'theme' => Theme::theme($folder, $data['value']),
                    'font' => Theme::fonts($folder, $data['value']),
                    'corners' => Theme::corners($folder, $data['value']),
                    'spacing' => Theme::spacing($folder, $data['value']),
                    'colour' => Theme::recolour($folder, $data['from'], $data['to']),
                });
            } catch (RezaiProblem $e) {
                throw ValidationException::withMessages(['request' => $e->getMessage()]);
            }

            return $this->answer($project);
        });
    }

    private function stepBack(RezaiProject $project): void
    {
        if (! $project->canStepBack()) {
            throw new RezaiProblem('There is nothing to undo.');
        }
        Design::restore($project->folder($project->version));
        $messages = $project->messages;
        $last = array_pop($messages);
        $count = max(0, ($last['count'] ?? 1) - 1);
        $last['count'] = $count;
        $last['text'] = $count === 0 ? 'You undid your changes.' : ($count === 1 ? 'You changed 1 thing yourself.' : "You changed {$count} things yourself.");
        $project->forceFill(['messages' => [...$messages, $last]])->save();
        $project->touch();
    }

    /** GET /api/me/rezai/photos?q= : stock pictures to choose from. */
    public function photos(Request $request): JsonResponse
    {
        $data = $request->validate(['q' => ['required', 'string', 'max:80']]);
        try {
            return response()->json(['data' => Photos::search($data['q'])]);
        } catch (RezaiProblem $e) {
            throw ValidationException::withMessages(['q' => $e->getMessage()]);
        }
    }

    /** POST /api/me/rezai/photos {id}: takes a stock picture, ready to put on the website. */
    public function takePhoto(Request $request): JsonResponse
    {
        $data = $request->validate(['id' => ['required', 'string', 'regex:/^(pb|px)-\d{1,12}$/']]);
        $path = tempnam(sys_get_temp_dir(), 'rzstock');
        try {
            File::put($path, Photos::download($data['id']));
            $id = Pictures::keep($request->user()->id, new UploadedFile($path, 'stock.jpg', 'image/jpeg', null, true));
        } catch (RezaiProblem $e) {
            throw ValidationException::withMessages(['id' => $e->getMessage()]);
        } finally {
            File::delete($path);
        }

        return response()->json(['data' => ['id' => $id]], 201);
    }

    /** @param  \Closure(string): void  $change  makes the change in the folder of the version being written */
    private function byHand(RezaiProject $project, \Closure $change): void
    {
        // Changes made by hand one after another are one version, so they do not push out the older ones.
        $messages = $project->messages ?? [];
        $last = end($messages) ?: [];
        $more = ($last['kind'] ?? '') === 'edit' && ($last['version'] ?? 0) === $project->version && $project->published_version !== $project->version;
        $next = $more ? $project->version : $project->version + 1;
        if (! $more) {
            File::deleteDirectory($project->folder($next));
            File::copyDirectory($project->folder($project->version), $project->folder($next));
        }
        if (! $more) {
            File::deleteDirectory($project->folder($next).'.undo');
        }
        Design::remember($project->folder($next));
        $change($project->folder($next));

        $count = $more ? ($last['count'] ?? 1) + 1 : 1;
        if ($more) {
            array_pop($messages);
            $project->messages = $messages;
        }
        $project->say('ai', $count === 1 ? 'You changed 1 thing yourself.' : "You changed {$count} things yourself.", ['kind' => 'edit', 'count' => $count, 'label' => 'Your own changes', 'version' => $next]);
        $project->forceFill(['status' => 'ready', 'step' => null, 'error' => null, 'version' => $next])->save();
        $project->touch();
        File::deleteDirectory($project->folder($next - (int) config('rezai.versions_kept')));
        File::deleteDirectory($project->folder($next - (int) config('rezai.versions_kept')).'.undo');
    }

    /** Puts the website at name.sites.rezlify.com, or updates it there. */
    public function publish(Request $request, string $id): JsonResponse
    {
        $project = $this->mine($request, $id);
        $this->notBusy($project);
        if ($project->version < 1) {
            throw ValidationException::withMessages(['name' => 'Build the website first.']);
        }
        $site = $project->site;
        abort_if($site?->removed_at !== null, 403, 'Rezlify removed this website, so it cannot be published. Contact support.');

        $new = $site === null;
        if ($new) {
            $name = strtolower(trim((string) $request->input('name')));
            if (HostedSite::query()->where('user_id', $project->user_id)->count() >= config('hosting.sites_per_user')) {
                throw ValidationException::withMessages(['name' => 'You can have up to '.config('hosting.sites_per_user').' published websites. Delete one first.']);
            }
            if ($problem = Hosting::nameProblem($name)) {
                throw ValidationException::withMessages(['name' => $problem]);
            }
            try {
                $site = HostedSite::create(['user_id' => $project->user_id, 'name' => $name]);
            } catch (UniqueConstraintViolationException) {
                throw ValidationException::withMessages(['name' => 'That address is taken.']);
            }
        }

        $from = $project->folder($project->version);
        try {
            Hosting::publish($site, 'ai', function (string $to) use ($from, $site) {
                File::copyDirectory($from, $to);
                // Forms on the live website send their messages to its owner.
                Forms::wireFolder($to, url('/api/site-forms/'.$site->name));
                $files = File::allFiles($to);

                return ['files' => count($files), 'bytes' => (int) array_sum(array_map(fn ($f) => $f->getSize(), $files))];
            });
        } catch (\Throwable $e) {
            if ($new) {
                $site->delete();
            }
            throw $e;
        }
        $project->forceFill(['hosted_site_id' => $site->id, 'published_version' => $project->version])->save();

        return $this->answer($project->load('site'));
    }

    /** The project goes. A published website stays up; it is managed with the person's other websites. */
    public function destroy(Request $request, string $id): JsonResponse
    {
        Projects::delete($this->mine($request, $id));

        return response()->json(['data' => ['deleted' => true]]);
    }

    /**
     * An unpublished website's file. The pages were written by AI from a stranger's words, and this is the API's own
     * address, so the browser is told to treat them as belonging to nowhere (sandbox without same-origin).
     */
    public function preview(string $token, string $path): \Symfony\Component\HttpFoundation\Response
    {
        $project = RezaiProject::query()->where('preview_token', $token)->firstOrFail();
        $version = $project->version;
        // Pictures of the website being built are shown as they arrive.
        if ($project->status === 'working' && str_starts_with($path, 'building/images/')) {
            $version++;
            $path = substr($path, strlen('building/'));
        }
        $root = realpath($project->folder($version));
        $file = $root ? realpath($root.'/'.$path) : false;
        abort_unless($file && str_starts_with($file, $root.'/') && is_file($file), 404);

        $type = ['html' => 'text/html; charset=utf-8', 'css' => 'text/css; charset=utf-8', 'js' => 'text/javascript; charset=utf-8',
            'svg' => 'image/svg+xml', 'json' => 'application/json', 'txt' => 'text/plain; charset=utf-8', 'jpg' => 'image/jpeg', 'png' => 'image/png'][pathinfo($file, PATHINFO_EXTENSION)];

        // While they edit by hand, the page also says what was tapped.
        $editing = request()->boolean('edit') && str_ends_with($file, '.html');
        if ($editing) {
            try {
                $marked = VisualEdit::mark(File::get($file));
            } catch (RezaiProblem) {
                $editing = false;
            }
        }
        // A form in the preview says it is a preview instead of sending anything.
        $made = $editing ? $marked : null;
        if (str_ends_with($file, '.html') && str_contains($html = $made ?? File::get($file), 'data-rz-form')) {
            $made = Forms::wire($html, url('/api/site-forms-preview'));
        }
        $headers = [
            'Content-Type' => $type,
            'Content-Security-Policy' => 'sandbox allow-scripts allow-forms allow-popups allow-popups-to-escape-sandbox; frame-ancestors https://*.rezlify.com http://localhost:3000',
            'X-Content-Type-Options' => 'nosniff',
            'X-Robots-Tag' => 'noindex, nofollow',
            'Referrer-Policy' => 'no-referrer',
        ];
        $response = $made !== null ? response($made, 200, $headers) : response()->file($file, $headers);
        $response->headers->set('Cache-Control', 'no-store, private');

        return $response;
    }

    /** With a worker running, the build happens there. Without one, after this request has been answered. */
    private function start(RezaiProject $project, string $request, array $pictures = []): void
    {
        if (config('rezai.queue')) {
            BuildRezaiSite::dispatch($project->id, $request, $pictures)->onConnection('rezai');
        } else {
            BuildRezaiSite::dispatchAfterResponse($project->id, $request, $pictures);
        }
    }

    private function begin(RezaiProject $project, string $request, array $pictures = []): void
    {
        abort_unless(in_array(Str::before((string) config('rezai.model'), ':'), Llm::providers(), true), 503, 'Rezlify AI is not switched on yet.');
        Credits::mustHave($project->user_id, Credits::cost($project), $project->version > 0);
        $project->say('you', self::withNote($request, $pictures));
        $project->forceFill(['status' => 'working', 'step' => config('rezai.queue') ? 'queued' : 'design', 'pages' => [], 'error' => null])->save();
        // A change to a failed project must restart the clock even if nothing else differs.
        $project->touch();
        Projects::charge($project);
    }

    /** One build per person at a time, even if two requests arrive together. */
    private function oneAtATime(string $user, \Closure $work): RezaiProject
    {
        return Cache::lock('rezai:start:'.$user, 20)->block(5, function () use ($user, $work) {
            $busy = RezaiProject::query()->where('user_id', $user)->where('status', 'working')->get()
                ->contains(fn (RezaiProject $p) => $p->present()['status'] === 'working');
            if ($busy) {
                throw ValidationException::withMessages(['request' => 'Wait for the website that is being built to finish.']);
            }

            return $work();
        });
    }

    private function notBusy(RezaiProject $project): void
    {
        if ($project->present()['status'] === 'working') {
            throw ValidationException::withMessages(['request' => 'Wait for the build to finish.']);
        }
    }

    private function mine(Request $request, string $id): RezaiProject
    {
        return RezaiProject::query()->with('site')->where('user_id', $request->user()->id)->findOrFail($id);
    }

    private function answerWithKeys(RezaiProject $project, string $page): JsonResponse
    {
        $answer = $this->answer($project);
        $file = $project->folder($project->version).'/'.$page;

        return $answer->setData(['data' => $answer->getData(true)['data'] + ['keys' => is_file($file) ? Design::keys(File::get($file)) : []]]);
    }

    private function answer(RezaiProject $project, int $status = 200): JsonResponse
    {
        return response()->json(['data' => $project->present() + ['left_today' => Projects::left($project->user_id), 'paid_left' => Credits::paidLeft($project->user_id)]], $status);
    }
}
