<?php

namespace App\Http\Controllers\Admin;

use App\Actions\ResolveSlug;
use App\Http\Controllers\Concerns\CreatesBroadcastDraft;
use App\Http\Controllers\Concerns\ManagesFlatCards;
use App\Http\Controllers\Concerns\SyncsPageContent;
use App\Http\Controllers\Controller;
use App\Http\Requests\EventRequest;
use App\Models\Event;
use App\Support\Blocks;
use App\Support\CardTone;
use App\Support\EventEditorData;
use App\Support\Locales;
use Carbon\Carbon;
use Illuminate\Contracts\View\View;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class EventController extends Controller
{
    use CreatesBroadcastDraft;
    use ManagesFlatCards;
    use SyncsPageContent;

    private const TEXT_FIELDS = ['type', 'date_label', 'title', 'description'];

    public function __construct(private readonly ResolveSlug $slugger)
    {
    }

    public function index(): View
    {
        $events = Event::with('translations')->ordered()->get();

        return view('admin.events.index', compact('events'));
    }

    /** Порядок новостей на сайте: приходит списком id в новом порядке (перетаскивание и кнопки в списке). */
    public function reorder(Request $request): JsonResponse
    {
        $data = $request->validate([
            'ids' => ['required', 'array', 'min:1'],
            'ids.*' => ['integer', 'exists:events,id'],
        ]);

        Event::applyOrder($data['ids']);

        return response()->json(['ok' => true]);
    }

    public function create(): View
    {
        $event = new Event(['tone' => CardTone::DEFAULT]);

        return view('admin.events.create', ['event' => $event, 'editor' => EventEditorData::make($event)]);
    }

    public function store(EventRequest $request): RedirectResponse
    {
        $event = DB::transaction(function () use ($request) {
            $translations = $request->validated('translations', []);

            $event = Event::create([
                'slug' => $this->slugFor(new Event(), $request),
                'image_path' => Blocks::normalizePath($request->validated('image_path')),
                'tone' => $request->validated('tone'),
                'starts_at' => $request->validated('starts_at'),
                'url' => $request->validated('url'),
                'is_published' => $request->boolean('is_published'),
                // Новая новость встаёт первой: позиция на единицу меньше самой первой (колонка знаковая, ≤ 0 допустимо).
                'position' => (Event::min('position') ?? 1) - 1,
            ]);

            $this->syncFlatTranslations($event, $translations, self::TEXT_FIELDS);
            $this->syncContent($event, $translations);

            return $event;
        });

        return redirect()->route('admin.events.index')->with('success', trim(__('Новость добавлена.').' '.$this->broadcastDraftNote($request, $event)));
    }

    public function edit(Event $event): View
    {
        $event->load('translations');

        return view('admin.events.edit', ['event' => $event, 'editor' => EventEditorData::make($event)]);
    }

    public function update(EventRequest $request, Event $event): RedirectResponse
    {
        DB::transaction(function () use ($request, $event) {
            $translations = $this->refreshDateLabels($event, $request->validated('starts_at'), $request->validated('translations', []));

            $event->update([
                'slug' => $this->slugFor($event, $request),
                'image_path' => Blocks::normalizePath($request->validated('image_path')),
                'tone' => $request->validated('tone'),
                'starts_at' => $request->validated('starts_at'),
                'url' => $request->validated('url'),
                'is_published' => $request->boolean('is_published'),
            ]);

            $this->syncFlatTranslations($event, $translations, self::TEXT_FIELDS);
            $this->syncContent($event, $translations);
        });

        return redirect()->route('admin.events.index')->with('success', trim(__('Новость сохранена.').' '.$this->broadcastDraftNote($request, $event)));
    }

    /**
     * Дата публикации поменялась: подпись, которая сама является датой («27 октября 2026», так её пишут сидеры, или
     * «20.05.2026»), становится подписью новой даты. Свой текст редактора («Открыт набор», «30 мая — 2 июня») не
     * трогается; если дату убрали, такая подпись тоже убирается. Без этого новая дата в форме ничего бы не меняла:
     * подпись главнее даты.
     *
     * @param  array<string, array<string, mixed>>  $translations
     * @return array<string, array<string, mixed>>
     */
    private function refreshDateLabels(Event $event, ?string $newDate, array $translations): array
    {
        $old = $event->starts_at;
        $new = filled($newDate) ? Carbon::parse($newDate) : null;

        if ($old === null || $old->toDateString() === $new?->toDateString()) {
            return $translations;
        }

        foreach (Locales::ALL as $locale) {
            $label = trim((string) ($translations[$locale]['date_label'] ?? ''));

            if ($label !== '' && Event::isPlainDateLabel($label)) {
                $translations[$locale]['date_label'] = $new === null ? null : Event::dateLabelWithYear($new, $locale);
            }
        }

        return $translations;
    }

    public function destroy(Event $event): RedirectResponse
    {
        $event->delete();

        return redirect()->route('admin.events.index')->with('success', __('Новость удалена.'));
    }

    public function move(Request $request, Event $event): RedirectResponse
    {
        $this->moveByPosition($event, $request->string('direction')->toString());

        return redirect()->route('admin.events.index');
    }

    /**
     * Адрес страницы: введённый вручную или из русского названия; осмысленный адрес, однажды заданный,
     * не перезаписывается. Название обрезается: после транслитерации оно длиннее, а колонка ограничена.
     */
    private function slugFor(Event $event, EventRequest $request): string
    {
        $title = (string) $request->validated('translations.ru.title', '');

        return $this->slugger->handle($event, $request->validated('slug'), mb_substr($title, 0, 80));
    }
}
