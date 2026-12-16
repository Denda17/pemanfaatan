<?php

namespace App\Filament\Resources\BookingResource\Pages;

use App\Filament\Resources\BookingResource;
use App\Filament\Resources\BookingResource\RelationManagers\TerminPaymentsRelationManager;
use App\Models\Booking;
use Closure;
use Filament\Actions;
use Filament\Resources\Components\Tab;
use Filament\Resources\Pages\ListRecords;
use Illuminate\Database\Eloquent\Builder;

class ListBookings extends ListRecords
{
    protected static string $resource = BookingResource::class;

    /** Tab daftar yang tujuan kerjanya pembayaran: klik baris langsung membuka bagian Pelunasan Uang Sewa. */
    private const PAYMENT_TABS = ['minta_kode_bayar', 'verifikasi_bayar'];

    protected function getTableRecordUrlUsing(): ?Closure
    {
        return function (Booking $record): ?string {
            if (! BookingResource::canEdit($record)) {
                return null;
            }

            $parameters = ['record' => $record];

            if (in_array($this->activeTab, self::PAYMENT_TABS, true)) {
                $parameters['activeRelationManager'] = array_search(TerminPaymentsRelationManager::class, BookingResource::getRelations(), true);
            }

            return BookingResource::getUrl('edit', $parameters);
        };
    }

    protected function getHeaderActions(): array
    {
        return [
            Actions\CreateAction::make()
                ->label('Input Pengajuan Manual')
                ->icon('heroicon-m-plus'),
        ];
    }

    public function getTabs(): array
    {
        $baruCount = Booking::where('status', 'pending')->count();
        $verifikasiCount = Booking::stillOpen()->where(function (Builder $q): void {
            $q->where('status', 'document_review')
                ->orWhereHas('documents', fn (Builder $dq) => $dq->where('status_verifikasi', 'pending'));
        })->count();
        $bcCount = Booking::where('status', 'beauty_contest')->count();
        $mintaKodeCount = Booking::stillOpen()->whereHas('payments', fn (Builder $q) => $q->where('status_pembayaran', 'kode_diminta'))->count();
        $verifBayarCount = Booking::stillOpen()->whereHas('payments', function (Builder $q): void {
            $q->where('status_pembayaran', 'pending_verifikasi')
                ->orWhere(function (Builder $sub): void {
                    $sub->where('status_pembayaran', '!=', 'lunas')
                        ->whereNotNull('tanggal_jatuh_tempo')
                        ->whereDate('tanggal_jatuh_tempo', '<', today());
                });
        })->count();

        $lewatBatasCount = Booking::signingDeadlineLapsed()->count();
        $mendekatiBatasCount = Booking::signingDeadlineApproaching()->count();

        return [
            'semua' => Tab::make('Semua'),

            'baru' => Tab::make('Baru Masuk')
                ->icon('heroicon-m-inbox-arrow-down')
                ->badge($baruCount > 0 ? $baruCount : null)
                ->badgeColor('warning')
                ->modifyQueryUsing(fn (Builder $query) => $query->where('status', 'pending')),

            'perlu_verifikasi' => Tab::make('Verifikasi Berkas')
                ->icon('heroicon-m-clipboard-document-check')
                ->badge($verifikasiCount > 0 ? $verifikasiCount : null)
                ->badgeColor('primary')
                ->modifyQueryUsing(fn (Builder $query) => $query->stillOpen()->where(function (Builder $q): void {
                    $q->where('status', 'document_review')
                        ->orWhereHas('documents', fn (Builder $dq) => $dq->where('status_verifikasi', 'pending'));
                })),

            'beauty_contest' => Tab::make('Beauty Contest')
                ->icon('heroicon-m-trophy')
                ->badge($bcCount > 0 ? $bcCount : null)
                ->badgeColor('purple')
                ->modifyQueryUsing(fn (Builder $query) => $query->where('status', 'beauty_contest')),

            'minta_kode_bayar' => Tab::make('Minta Surat Pembayaran')
                ->icon('heroicon-m-qr-code')
                ->badge($mintaKodeCount > 0 ? $mintaKodeCount : null)
                ->badgeColor('info')
                ->modifyQueryUsing(fn (Builder $query) => $query->stillOpen()->whereHas('payments', fn (Builder $q) => $q->where('status_pembayaran', 'kode_diminta'))),

            'verifikasi_bayar' => Tab::make('Setoran & Jatuh Tempo')
                ->icon('heroicon-m-banknotes')
                ->badge($verifBayarCount > 0 ? $verifBayarCount : null)
                ->badgeColor('danger')
                ->modifyQueryUsing(fn (Builder $query) => $query->stillOpen()->whereHas('payments', function (Builder $q): void {
                    $q->where('status_pembayaran', 'pending_verifikasi')
                        ->orWhere(function (Builder $sub): void {
                            $sub->where('status_pembayaran', '!=', 'lunas')
                                ->whereNotNull('tanggal_jatuh_tempo')
                                ->whereDate('tanggal_jatuh_tempo', '<', today());
                        });
                })),

            'lewat_batas' => Tab::make('Lewat Batas')
                ->icon('heroicon-m-exclamation-triangle')
                ->badge($lewatBatasCount > 0 ? $lewatBatasCount : null)
                ->badgeColor('danger')
                ->modifyQueryUsing(fn (Builder $query) => $query->signingDeadlineLapsed()),

            'mendekati_batas' => Tab::make('Mendekati Batas')
                ->icon('heroicon-m-clock')
                ->badge($mendekatiBatasCount > 0 ? $mendekatiBatasCount : null)
                ->badgeColor('warning')
                ->modifyQueryUsing(fn (Builder $query) => $query->signingDeadlineApproaching()),

            'aktif' => Tab::make('Persetujuan / PKS Aktif')
                ->icon('heroicon-m-check-badge')
                ->modifyQueryUsing(fn (Builder $query) => $query->whereIn('status', ['governor_approval', 'approved', 'contract_signed'])),

            'arsip' => Tab::make('Ditolak / Gugur')
                ->modifyQueryUsing(fn (Builder $query) => $query->whereIn('status', Booking::CLOSED_STATUSES)),
        ];
    }
}
