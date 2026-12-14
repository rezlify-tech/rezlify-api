<?php

use App\Models\SermonBook;
use App\Models\SiteAudio;
use App\Models\User;
use App\Services\Transcribe\SpeechToText;
use App\Support\AudioSplit;
use App\Support\ImageStore;
use App\Support\Paragraphs;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;

uses(RefreshDatabase::class);

beforeEach(function () {
    Storage::fake(ImageStore::disk());
    Storage::fake('local');
    config(['transcribe.driver' => 'groq', 'transcribe.groq.key' => 'gsk_test', 'transcribe.groq.base_url' => 'https://api.groq.com/openai/v1']);
    $this->owner = User::factory()->create();
    Sanctum::actingAs($this->owner);
    SpeechToText::$sleeper = fn (int $s) => null;
    AudioSplit::$fake = function (string $file, string $dir): array {
        file_put_contents("{$dir}/part000.mp3", 'a');
        file_put_contents("{$dir}/part001.mp3", 'b');

        return ["{$dir}/part000.mp3", "{$dir}/part001.mp3"];
    };
});

afterEach(function () {
    SpeechToText::$sleeper = null;
    AudioSplit::$fake = null;
});

function tcAudio(User $user, array $over = []): SiteAudio
{
    Storage::disk(ImageStore::disk())->put('aud/1/play.mp3', 'audio bytes');
    $a = new SiteAudio();
    $a->forceFill(array_merge([
        'user_id' => $user->id, 'title' => 'Sunday message', 'original_name' => 's.mp3', 'original_path' => 'aud/1/s.mp3', 'play_path' => 'aud/1/play.mp3',
        'original_bytes' => 10, 'play_bytes' => 10, 'seconds' => 1500, 'status' => 'ready',
    ], $over))->save();

    return $a;
}

function tcSpeech(array ...$answers): void
{
    Http::swap(new \Illuminate\Http\Client\Factory());
    $seq = Http::sequence();
    foreach ($answers as $a) {
        $seq->push(...$a);
    }
    Http::fake(['api.groq.com/*' => $seq]);
}

it('turns a recording into a book with its text, piece by piece', function () {
    tcSpeech([['text' => 'Good morning church. Today we look at grace. It is not earned.']], [['text' => 'Paul writes to people who knew failure. So we pray.']]);
    $audio = tcAudio($this->owner);

    $res = $this->postJson('/api/me/books/from-audio', ['audio_id' => $audio->id, 'author' => 'Pastor Bello'])->assertCreated();

    expect($res->json('data.title'))->toBe('Sunday message')->and($res->json('data.audio_id'))->toBe($audio->id);
    $book = SermonBook::findOrFail($res->json('data.id'));
    expect($book->transcript_status)->toBe('ready')
        ->and($book->transcript_progress)->toBe(100)
        ->and($book->chapters)->toHaveCount(1)
        ->and($book->chapters[0]['body'])->toContain('Good morning church.')->toContain('So we pray.')
        ->and($this->getJson("/api/me/books/{$book->id}")->json('data.transcript.status'))->toBe('ready');
    Http::assertSentCount(2);
    Http::assertSent(fn ($r) => str_contains($r->url(), '/audio/transcriptions') && $r->hasHeader('Authorization', 'Bearer gsk_test'));
});

it('says so when transcribing is not switched on', function () {
    config(['transcribe.groq.key' => '']);
    $audio = tcAudio($this->owner);

    $this->postJson('/api/me/books/from-audio', ['audio_id' => $audio->id])->assertStatus(503);
    expect(SermonBook::count())->toBe(0);
});

it('uses only the person\'s own ready recordings that are not too long', function () {
    tcSpeech([['text' => 'Hello there.']]);
    $other = tcAudio(User::factory()->create());
    $this->postJson('/api/me/books/from-audio', ['audio_id' => $other->id])->assertNotFound();

    $busy = tcAudio($this->owner, ['status' => 'processing', 'play_path' => null]);
    $this->postJson('/api/me/books/from-audio', ['audio_id' => $busy->id])->assertStatus(422);

    $long = tcAudio($this->owner, ['seconds' => 14500]);
    $this->postJson('/api/me/books/from-audio', ['audio_id' => $long->id])->assertStatus(422);

    expect(SermonBook::count())->toBe(0);
});

it('waits and tries again when the free service says it is busy', function () {
    tcSpeech([[], 429, ['retry-after' => '3']], [['text' => 'First piece. Done here.']], [['text' => 'Second piece.']]);
    $audio = tcAudio($this->owner);

    $res = $this->postJson('/api/me/books/from-audio', ['audio_id' => $audio->id])->assertCreated();

    expect(SermonBook::findOrFail($res->json('data.id'))->transcript_status)->toBe('ready');
    Http::assertSentCount(3);
});

it('fails kindly, and can be tried again', function () {
    tcSpeech([['error' => 'boom'], 500]);
    $audio = tcAudio($this->owner);

    $res = $this->postJson('/api/me/books/from-audio', ['audio_id' => $audio->id])->assertCreated();
    $id = $res->json('data.id');
    $book = SermonBook::findOrFail($id);
    expect($book->transcript_status)->toBe('failed')->and($book->transcript_error)->toBe('This recording could not be turned into text. Please try again.')->and($book->chapters)->toBe([]);

    tcSpeech([['text' => 'One.']], [['text' => 'Two.']]);
    $this->postJson("/api/me/books/{$id}/transcript/retry")->assertOk();
    expect(SermonBook::findOrFail($id)->transcript_status)->toBe('ready');

    $this->postJson("/api/me/books/{$id}/transcript/retry")->assertStatus(422);
});

it('fails when the recording has no speech in it', function () {
    tcSpeech([['text' => '']], [['text' => '  ']]);
    $audio = tcAudio($this->owner);

    $id = $this->postJson('/api/me/books/from-audio', ['audio_id' => $audio->id])->assertCreated()->json('data.id');

    expect(SermonBook::findOrFail($id)->transcript_error)->toBe('No speech could be found in this recording.');
});

it('groups spoken sentences into paragraphs', function () {
    $text = 'One is here. Two is here. Three is here. Four is here. Five is here. Six is here.';

    expect(Paragraphs::from($text))->toBe("One is here. Two is here. Three is here. Four is here.\n\nFive is here. Six is here.")
        ->and(Paragraphs::from('   '))->toBe('');
});
