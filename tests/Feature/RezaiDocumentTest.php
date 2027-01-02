<?php

use App\Models\RezaiProject;
use App\Models\User;
use App\Services\Rezai\Documents;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Laravel\Sanctum\Sanctum;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->root = sys_get_temp_dir().'/rz-docs-'.uniqid();
    config(['rezai.path' => $this->root, 'rezai.model' => 'gemini:test-model', 'rezai.keys' => ['gemini' => 'k']]);
    Bus::fake();
    Http::preventStrayRequests();
    Sanctum::actingAs($this->user = User::factory()->create());
});

afterEach(fn () => File::deleteDirectory($this->root));

function rezaiWordFile(string $words): UploadedFile
{
    $path = tempnam(sys_get_temp_dir(), 'rzdoc');
    $zip = new ZipArchive;
    $zip->open($path, ZipArchive::OVERWRITE);
    $zip->addFromString('word/document.xml', "<w:document><w:body><w:p><w:r><w:t>{$words}</w:t></w:r></w:p></w:body></w:document>");
    $zip->close();

    return new UploadedFile($path, 'list.docx', null, null, true);
}

it('reads Word and PDF files and refuses others', function () {
    $id = $this->postJson('/api/me/rezai/documents', ['document' => rezaiWordFile('Knotless braids &amp; wash')])->assertCreated()->json('data.id');
    expect(File::get(Documents::find($this->user->id, $id)))->toBe('Knotless braids & wash');

    $pdf = $this->postJson('/api/me/rezai/documents', ['document' => UploadedFile::fake()->createWithContent('a.pdf', "%PDF-1.4\nhello")])->assertCreated()->json('data.id');
    expect(Documents::find($this->user->id, $pdf))->toEndWith('.pdf');

    $this->postJson('/api/me/rezai/documents', ['document' => UploadedFile::fake()->createWithContent('a.docx', 'not a word file')])->assertStatus(422);
});

it('saves business details and sends them with files to the builder', function () {
    $this->postJson('/api/me/rezai', ['request' => 'A website for my salon', 'business' => true])->assertStatus(422);
    $this->putJson('/api/me/rezai/profile', ['business' => ['name' => 'Sela Hair', 'phone' => '0800 000 0000', 'address' => '']])
        ->assertOk()->assertJsonPath('data.business.name', 'Sela Hair')->assertJsonMissingPath('data.business.address');
    $this->getJson('/api/me/rezai/profile')->assertJsonPath('data.business.phone', '0800 000 0000');

    $doc = $this->postJson('/api/me/rezai/documents', ['document' => rezaiWordFile('Prices')])->json('data.id');
    $this->postJson('/api/me/rezai', ['request' => 'A website for my salon', 'business' => true, 'documents' => [$doc]])->assertStatus(202);
    $said = RezaiProject::query()->sole()->messages[0]['text'];
    expect($said)->toContain('(Added: 1 file and your business details)');

    $sent = Documents::forModel(['role' => 'doc', 'path' => Documents::find($this->user->id, $doc)]);
    expect($sent['mime'])->toBe('text/plain')->and(base64_decode($sent['data']))->toBe('Prices');

    $this->putJson('/api/me/rezai/profile', ['business' => []])->assertOk();
    expect((array) $this->getJson('/api/me/rezai/profile')->json('data.business'))->toBe([]);

    Sanctum::actingAs(User::factory()->create());
    $this->postJson('/api/me/rezai', ['request' => 'A website for my shop', 'documents' => [$doc]])->assertStatus(422);
});
