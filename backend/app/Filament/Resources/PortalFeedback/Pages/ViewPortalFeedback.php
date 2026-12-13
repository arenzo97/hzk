<?php

namespace App\Filament\Resources\PortalFeedback\Pages;

use App\Enums\FeedbackStatus;
use App\Filament\Resources\PortalFeedback\PortalFeedbackResource;
use App\Models\PortalFeedback;
use App\Portal\Support\FeedbackInbox;
use Filament\Actions\Action;
use Filament\Actions\DeleteAction;
use Filament\Resources\Pages\ViewRecord;

class ViewPortalFeedback extends ViewRecord
{
    protected static string $resource = PortalFeedbackResource::class;

    protected function getHeaderActions(): array
    {
        return [
            Action::make('resolve')
                ->label('Mark resolved')
                ->icon('heroicon-o-check')
                ->color('success')
                ->visible(fn (PortalFeedback $record): bool => $record->status === FeedbackStatus::New && auth()->user()?->can('update', $record))
                ->action(function (PortalFeedback $record): void {
                    app(FeedbackInbox::class)->resolve($record, auth()->user());
                    $this->refreshFormData(['status', 'resolved_at', 'resolved_by']);
                }),
            Action::make('reopen')
                ->label('Reopen')
                ->icon('heroicon-o-arrow-path')
                ->color('gray')
                ->visible(fn (PortalFeedback $record): bool => $record->status === FeedbackStatus::Resolved && auth()->user()?->can('update', $record))
                ->action(function (PortalFeedback $record): void {
                    app(FeedbackInbox::class)->reopen($record);
                    $this->refreshFormData(['status', 'resolved_at', 'resolved_by']);
                }),
            DeleteAction::make()
                ->successRedirectUrl(fn (): string => PortalFeedbackResource::getUrl()),
        ];
    }
}
