<?php

namespace App\Filament\Resources\AttendanceResource\Pages;

use App\Enums\ServiceTime;
use App\Filament\Resources\AttendanceResource;
use App\Services\AttendanceNotificationService;
use Filament\Resources\Pages\CreateRecord;

class CreateAttendance extends CreateRecord
{
    protected static string $resource = AttendanceResource::class;

    protected function mutateFormDataBeforeCreate(array $data): array
    {
        $now = now();
        $data['check_in'] = $now;
        $data['check_out'] = null;
        $data['service'] = ServiceTime::fromHour($now->hour);

        return $data;
    }

    protected function getRedirectUrl(): string
    {
        return $this->getResource()::getUrl('index');
    }

    protected function afterCreate(): void
    {
        $kid = $this->record->kid;
        $contact = $this->record->contact;

        if ($kid && $contact) {
            app(AttendanceNotificationService::class)->notifyCheckIn($this->record);

            // Abrir el diálogo de impresión en la misma página
            $this->js("
                const printContent = document.createElement('div');
                printContent.innerHTML = `".view('components.sticker', [
                'kid' => $kid,
                'contact' => $contact,
                'attendance' => $this->record,
            ])->render()."`;
                printContent.style.display = 'none';
                document.body.appendChild(printContent);

                const originalContent = document.body.innerHTML;
                document.body.innerHTML = printContent.innerHTML;

                window.print();

                document.body.innerHTML = originalContent;
            ");
        }
    }
}
