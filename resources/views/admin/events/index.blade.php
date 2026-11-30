<x-layouts.admin :title="__('Новости')">
    <x-slot:actions>
        <a href="{{ route('admin.events.create') }}" class="btn-primary">{{ __('Добавить новость') }}</a>
    </x-slot:actions>

    @if($events->isEmpty())
        <div class="card text-center">
            <p class="text-reading text-ink-muted">{{ __('Новостей пока нет. Страница «Новости» покажет только шапку.') }}</p>
            <a href="{{ route('admin.events.create') }}" class="btn-primary mt-4">{{ __('Добавить новость') }}</a>
        </div>
    @else
        <p class="text-reading text-ink-muted">
            {{ __('Перетащите новость за значок слева (или нажмите стрелки), чтобы поменять порядок на сайте. Новые новости встают первыми.') }}
        </p>

        <div x-data="rowReorder(@js(route('admin.events.reorder')), @js(['saving' => __('Сохраняем порядок…'), 'saved' => __('Порядок сохранён.'), 'error' => __('Не удалось сохранить порядок. Обновите страницу и попробуйте ещё раз.')]))" class="overflow-x-auto">
            <p class="text-reading text-ink-muted min-h-[1.5rem]" role="status" aria-live="polite" x-text="message()"></p>
            <table class="data-table">
                <thead>
                    <tr>
                        <th class="w-28">{{ __('Порядок') }}</th>
                        <th class="w-24"></th>
                        <th>{{ __('Название') }}</th>
                        <th class="w-40">{{ __('Тип') }}</th>
                        <th class="w-40">{{ __('Дата') }}</th>
                        <th class="w-28">{{ __('Языки') }}</th>
                        <th class="w-28">{{ __('На сайте') }}</th>
                        <th class="w-40"></th>
                    </tr>
                </thead>
                <tbody x-ref="body" @dragover="over($event)" @drop.prevent>
                    @foreach($events as $event)
                        @php $ru = $event->rawTranslation('ru'); @endphp
                        <tr data-id="{{ $event->id }}" @dragstart="start($event)" @dragend="end()">
                            <td>
                                <x-admin.reorder-handle />
                            </td>
                            <td>
                                @if($event->imageUrl())
                                    <img src="{{ $event->imageUrl() }}" alt="" class="w-20 rounded-sm"
                                         style="aspect-ratio: 16/9; object-fit: cover">
                                @else
                                    <span class="grid w-20 place-items-center rounded-sm bg-surface-sunken text-ink-faint"
                                          style="aspect-ratio: 16/9">—</span>
                                @endif
                            </td>
                            <td>
                                <a href="{{ route('admin.events.edit', $event) }}" class="table-link">
                                    {{ $ru?->title ?: __('Без названия') }}
                                </a>
                                @if($event->hasBody() && filled($event->slug))
                                    <a href="{{ route('events.show', ['event' => $event->slug]) }}" target="_blank" rel="noopener"
                                       class="block text-caption text-ink-muted hover:underline">{{ __('Страница на сайте ↗') }}</a>
                                @endif
                            </td>
                            <td class="text-ink-muted">{{ $ru?->type ?: '—' }}</td>
                            <td class="text-ink-muted">{{ $event->dateLabel('ru') ?: '—' }}</td>
                            <td class="text-caption text-ink-muted">
                                {{ $event->translations->pluck('locale')->map(fn ($l) => strtoupper($l))->join(' · ') }}
                            </td>
                            <td><x-admin.status-badge :status="$event->is_published ? 'published' : 'draft'" /></td>
                            <td>
                                <div class="flex items-center justify-end gap-2">
                                    <a href="{{ route('admin.events.edit', $event) }}" class="btn-quiet">{{ __('Изменить') }}</a>
                                    <x-admin.delete-button :action="route('admin.events.destroy', $event)"
                                        :subject="$ru?->title ?: __('новость')" :noun="__('новость')" />
                                </div>
                            </td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
    @endif
</x-layouts.admin>
