<?php

namespace App\Providers;

use App\Domain\Documents\DocumentClassifier;
use App\Domain\Documents\DocumentPipeline;
use App\Domain\Documents\DuplicateHint;
use App\Domain\Documents\TextExtractor;
use App\Domain\Extraction\ClaudeApiExtractor;
use App\Domain\Extraction\RulesExtractor;
use App\Domain\Ocr\NullAdapter;
use App\Domain\Ocr\OcrAdapter;
use App\Domain\Ocr\OcrDispatcher;
use App\Domain\Ocr\TesseractCliAdapter;
use Illuminate\Support\ServiceProvider;

class DocumentsServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        // Lokalni OCR ako je tesseract instaliran, inače Null (prijem radi, čeka radnika ili ručni unos).
        $this->app->singleton(OcrAdapter::class, function () {
            $tesseract = new TesseractCliAdapter;

            return $tesseract->available() ? $tesseract : new NullAdapter;
        });

        $this->app->singleton(DocumentPipeline::class, function ($app) {
            return new DocumentPipeline(
                $app->make(TextExtractor::class),
                $app->make(OcrDispatcher::class),
                [$app->make(RulesExtractor::class), $app->make(ClaudeApiExtractor::class)],
                $app->make(DocumentClassifier::class),
                $app->make(DuplicateHint::class),
            );
        });
    }
}
