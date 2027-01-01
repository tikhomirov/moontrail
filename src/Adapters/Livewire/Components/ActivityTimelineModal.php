<?php

declare(strict_types=1);

namespace MoonShine\MoonTrail\Adapters\Livewire\Components;

use Illuminate\View\View;
use Livewire\Attributes\Locked;
use Livewire\Attributes\On;
use Livewire\Component;
use MoonShine\MoonTrail\Support\RecordAuthorizationResolver;

final class ActivityTimelineModal extends Component
{
    public bool $isOpen = false;

    #[Locked]
    public ?string $modelClass = null;

    #[Locked]
    public int|string|null $modelId = null;

    #[Locked]
    public ?string $title = null;

    #[On('open-moontrail-timeline')]
    public function open(string $modelClass, int|string $modelId, ?string $title = null): void
    {
        $subject = app(RecordAuthorizationResolver::class)->subject($modelClass, $modelId);
        $this->modelClass = $subject->getMorphClass();
        $this->modelId = $modelId;
        $this->title = class_basename($subject->getMorphClass()) . ' #' . $modelId;
        $this->isOpen = true;
    }

    public function close(): void
    {
        $this->isOpen = false;
        $this->modelClass = null;
        $this->modelId = null;
        $this->title = null;
    }

    public function render(): View
    {
        return view('moontrail::livewire.activity-timeline-modal');
    }
}
