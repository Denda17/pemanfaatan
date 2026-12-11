<?php

namespace App\Filament\Resources\ApplicantRestrictionResource\Pages;

use App\Filament\Resources\ApplicantRestrictionResource;
use Filament\Resources\Pages\ListRecords;
use Filament\Support\Facades\FilamentView;
use Filament\Tables\View\TablesRenderHook;
use Illuminate\Support\HtmlString;

class ListApplicantRestrictions extends ListRecords
{
    protected static string $resource = ApplicantRestrictionResource::class;

    /**
     * Tabel lebar: tiap sel satu baris, ukuran huruf lebih kecil, dan bilah geser horizontal terlihat jelas.
     */
    public function boot(): void
    {
        FilamentView::registerRenderHook(
            TablesRenderHook::HEADER_BEFORE,
            fn (): HtmlString => new HtmlString(<<<'HTML'
                <span class="restriction-table-marker" hidden></span>
                <style>
                    .fi-ta:has(.restriction-table-marker), .fi-ta:has(.restriction-table-marker) .fi-ta-ctn { min-width: 0; max-width: 100%; }
                    .fi-ta:has(.restriction-table-marker) .fi-ta-content { overflow-x: auto !important; max-width: 100%; scrollbar-width: auto; scrollbar-color: #9ca3af #f3f4f6; }
                    .fi-ta:has(.restriction-table-marker) .fi-ta-content::-webkit-scrollbar { height: 14px; }
                    .fi-ta:has(.restriction-table-marker) .fi-ta-content::-webkit-scrollbar-track { background: #f3f4f6; }
                    .fi-ta:has(.restriction-table-marker) .fi-ta-content::-webkit-scrollbar-thumb { background: #9ca3af; border-radius: 7px; border: 3px solid #f3f4f6; }
                    .fi-ta:has(.restriction-table-marker) .fi-ta-table { width: max-content !important; min-width: 100% !important; }
                    .fi-ta:has(.restriction-table-marker) .fi-ta-header-cell, .fi-ta:has(.restriction-table-marker) .fi-ta-header-cell *,
                    .fi-ta:has(.restriction-table-marker) .fi-ta-cell, .fi-ta:has(.restriction-table-marker) .fi-ta-cell * { white-space: nowrap !important; overflow-wrap: normal !important; word-break: normal !important; }
                    .fi-ta:has(.restriction-table-marker) .fi-ta-header-cell { padding: .5rem .75rem; }
                    .fi-ta:has(.restriction-table-marker) .fi-ta-header-cell-label { font-size: .6875rem; line-height: 1rem; }
                    .fi-ta:has(.restriction-table-marker) .fi-ta-cell > * { padding-left: .75rem; padding-right: .75rem; }
                    .fi-ta:has(.restriction-table-marker) .fi-ta-text-item-label { font-size: .75rem; line-height: 1.1rem; }
                    .fi-ta:has(.restriction-table-marker) .fi-ta-text .text-sm { font-size: .6875rem; line-height: 1rem; }
                </style>
                HTML),
            scopes: static::class,
        );
    }
}
