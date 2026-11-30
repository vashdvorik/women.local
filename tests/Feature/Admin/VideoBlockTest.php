<?php

namespace Tests\Feature\Admin;

use App\Support\Blocks;
use App\Support\TranslationStatus;
use Tests\TestCase;

/** Блок «Видео YouTube» в тексте новости, публикации и возможности. */
class VideoBlockTest extends TestCase
{
    private function block(string $url, bool $vertical = false): array
    {
        return ['uid' => md5($url), 'type' => 'video', 'data' => ['url' => $url, 'vertical' => $vertical]];
    }

    public function test_the_block_is_kept_and_shared_between_languages(): void
    {
        $primary = Blocks::canonical([$this->block(' https://youtu.be/dQw4w9WgXcQ ', true)], Blocks::ARTICLE_KINDS);

        $this->assertSame(['url' => 'https://youtu.be/dQw4w9WgXcQ', 'vertical' => true], $primary[0]['data']);
        $this->assertSame($primary, Blocks::mergeTranslation($primary, []));
        $this->assertTrue(TranslationStatus::hasText($primary) === false);
    }

    public function test_both_themes_show_horizontal_players_and_a_row_of_vertical_ones(): void
    {
        $blocks = [
            $this->block('https://www.youtube.com/watch?v=aaaaaaaaaaa'),
            $this->block('https://www.youtube.com/shorts/bbbbbbbbbbb', true),
            $this->block('https://www.youtube.com/shorts/ccccccccccc', true),
            $this->block('не ссылка'),
        ];

        foreach (['miro', 'miro2'] as $theme) {
            $html = view("themes.public.{$theme}.partials.blocks", ['blocks' => $blocks, 'lang' => 'ru'])->render();

            foreach (['aaaaaaaaaaa', 'bbbbbbbbbbb', 'ccccccccccc'] as $id) {
                $this->assertStringContainsString("youtube-nocookie.com/embed/{$id}", $html);
            }

            $this->assertSame(3, substr_count($html, '<iframe'));
            $this->assertSame(1, substr_count($html, 'class="miro-prose__videos"'));
            $this->assertSame(2, substr_count($html, 'miro-prose__video--vertical'));
        }
    }

    public function test_a_foreign_link_cannot_inject_another_player(): void
    {
        $html = view('themes.public.miro.partials.blocks', [
            'blocks' => [$this->block('https://evil.example/"><script>alert(1)</script>')],
            'lang' => 'ru',
        ])->render();

        $this->assertStringNotContainsString('<iframe', $html);
        $this->assertStringNotContainsString('alert(1)', $html);
    }
}
