{{-- Проигрыватель YouTube прямо в тексте. Домен youtube-nocookie.com: cookie не ставятся, пока посетитель не включил
     видео; без чужих роликов в конце. referrerpolicy нужен YouTube, иначе он может отказаться играть. --}}
<iframe src="https://www.youtube-nocookie.com/embed/{{ $id }}?rel=0&playsinline=1&hl={{ $lang }}" title="YouTube"
        loading="lazy" allow="encrypted-media; picture-in-picture; fullscreen" allowfullscreen
        referrerpolicy="strict-origin-when-cross-origin"></iframe>
