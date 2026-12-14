<?php

declare(strict_types=1);

namespace App\Livewire\Portal;

use App\Models\Rota;
use App\Models\RotaAvailability as Answer;
use App\Models\User;
use App\Portal\Rotas\RotaAvailability;
use App\Portal\Sections\SectionDirectory;
use Illuminate\Contracts\View\View;
use Livewire\Attributes\Locked;
use Livewire\Component;

/** Managers' dates x members grid of availability answers. */
class RotaAvailabilityTable extends Component
{
    #[Locked]
    public int $rotaId = 0;

    public function mount(int $rotaId): void
    {
        $this->rotaId = $rotaId;
        $this->rota();
    }

    private function rota(): Rota
    {
        /** @var User $user */
        $user = auth()->user();

        $rota = Rota::query()->with('section')->find($this->rotaId);
        abort_if($rota === null, 404);

        $section = app(SectionDirectory::class)->findForUser($user, $rota->section->slug);
        abort_unless(app(SectionDirectory::class)->canManageRotas($user, $section), 403);

        return $rota;
    }

    public function render(): View
    {
        $rota = $this->rota();
        $members = $rota->section->memberUsers()->orderBy('users.first_name')->orderBy('users.last_name')->get();
        $dates = $rota->dates()->get();

        $answers = Answer::query()
            ->whereIn('rota_date_id', $dates->modelKeys())
            ->get()
            ->mapWithKeys(fn (Answer $a) => [$a->rota_date_id.'-'.$a->user_id => $a->status->value]);

        return view('livewire.portal.rota-availability-table', [
            'rota' => $rota,
            'members' => $members,
            'dates' => $dates,
            'answers' => $answers,
            'summary' => app(RotaAvailability::class)->summary($rota),
        ]);
    }
}
