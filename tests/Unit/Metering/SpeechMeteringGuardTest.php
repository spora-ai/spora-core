<?php

declare(strict_types=1);

use Spora\Metering\LlmUsage;
use Spora\Metering\MeteringContext;
use Spora\Metering\MeteringGuard;
use Spora\Metering\MeteringSubject;
use Spora\Metering\NullUsageMeter;
use Spora\Metering\SpeechSubject;
use Spora\Metering\ToolUsage;
use Spora\Metering\UsageDecision;
use Spora\Metering\UsageMeterInterface;

it('keeps old meters compatible and invokes successful speech persistence once', function () {
    $meter = new class implements UsageMeterInterface {
        public int $evaluations = 0;
        public function evaluate(MeteringContext $context, MeteringSubject $subject): ?UsageDecision
        {
            $this->evaluations++;
            return null;
        }
        public function recordLlmUsage(MeteringContext $context, LlmUsage $usage): void {}
        public function recordToolUsage(MeteringContext $context, ToolUsage $usage): void {}
    };
    $guard = new MeteringGuard($meter);
    $context = new MeteringContext(0, 0, 1, 1, false);
    $subject = new SpeechSubject('provider', 'model', 'media', 1000, false);
    expect($guard->supportsSpeech())->toBeFalse()
        ->and($guard->evaluateSpeech($context, $subject))->toBeNull();
    $writes = 0;
    expect($guard->settleSpeech($context, $subject, function () use (&$writes): void {
        $writes++;
    }))->toBeNull()
        ->and($writes)->toBe(1)
        ->and($meter->evaluations)->toBe(0);
    expect((new MeteringGuard(new NullUsageMeter()))->isActive())->toBeFalse();
});

it('denies speech admission when an opted-in meter cannot check usage', function () {
    $meter = new class implements UsageMeterInterface {
        public function evaluate(MeteringContext $context, MeteringSubject $subject): ?UsageDecision
        {
            return null;
        }
        public function recordLlmUsage(MeteringContext $context, LlmUsage $usage): void {}
        public function recordToolUsage(MeteringContext $context, ToolUsage $usage): void {}
        public function evaluateSpeech(MeteringContext $context, SpeechSubject $subject): ?UsageDecision
        {
            throw new RuntimeException('fixture failure');
        }
        public function settleSpeech(MeteringContext $context, SpeechSubject $subject, Closure $persistTranscript): null
        {
            $persistTranscript();
            return null;
        }
    };
    $guard = new MeteringGuard($meter);
    $decision = $guard->evaluateSpeech(
        new MeteringContext(0, 0, 1, 1, false),
        new SpeechSubject('provider', 'model', 'media', 1000, true),
    );
    expect($guard->supportsSpeech())->toBeTrue()->and($decision?->scope)->toBe('speech:admission');

    $context = new MeteringContext(0, 0, 1, 1, false);
    $subject = new SpeechSubject('provider', 'model', 'media', 1000, true);
    $settlement = $guard->settleSpeech($context, $subject, static function (): never {
        throw new RuntimeException('fixture transcript persistence failure');
    });
    expect($subject->kind())->toBe('speech')
        ->and($settlement?->scope)->toBe('speech:settlement')
        ->and($settlement?->isHard())->toBeTrue();
});

it('does not persist a transcript when speech settlement denies usage', function () {
    $meter = new class implements UsageMeterInterface {
        public function evaluate(MeteringContext $context, MeteringSubject $subject): ?UsageDecision
        {
            return null;
        }
        public function recordLlmUsage(MeteringContext $context, LlmUsage $usage): void {}
        public function recordToolUsage(MeteringContext $context, ToolUsage $usage): void {}
        public function settleSpeech(MeteringContext $context, SpeechSubject $subject, Closure $persistTranscript): UsageDecision
        {
            return new UsageDecision('limit reached');
        }
    };
    $writes = 0;
    $decision = (new MeteringGuard($meter))->settleSpeech(
        new MeteringContext(0, 0, 1, 1, false),
        new SpeechSubject('provider', 'model', 'media', null, false),
        function () use (&$writes): void {
            $writes++;
        },
    );
    expect($decision?->isHard())->toBeTrue()->and($writes)->toBe(0);
});
