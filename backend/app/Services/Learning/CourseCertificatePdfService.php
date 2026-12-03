<?php

namespace App\Services\Learning;

use App\Models\Certificate;
use chillerlan\QRCode\Output\QROutputInterface;
use chillerlan\QRCode\QRCode;
use chillerlan\QRCode\QROptions;
use Illuminate\Filesystem\FilesystemAdapter;
use Illuminate\Support\Facades\Storage;
use Mpdf\Mpdf;

class CourseCertificatePdfService
{
    public function contents(Certificate $certificate): string
    {
        $path = $this->relativePath($certificate);
        $disk = $this->disk();

        if (! $disk->exists($path)) {
            $disk->put($path, $this->generate($certificate));
        }

        return $disk->get($path);
    }

    public function relativePath(Certificate $certificate): string
    {
        $version = preg_replace('/[^a-zA-Z0-9_-]/', '', (string) config('certificates.template_version', 'v2')) ?: 'v2';

        return 'certificates/'.$version.'/'.$certificate->id.'.pdf';
    }

    public function disk(): FilesystemAdapter
    {
        return Storage::disk(config('filesystems.certificate_disk', 'private'));
    }

    private function generate(Certificate $certificate): string
    {
        $verifyUrl = rtrim((string) config('app.frontend_url'), '/').'/certificates/verify/'.$certificate->verification_token;
        $qrOptions = new QROptions([
            'outputType' => QROutputInterface::MARKUP_SVG,
            'outputBase64' => true,
            'scale' => 5,
        ]);
        $qrCode = (new QRCode($qrOptions))->render($verifyUrl);
        $logo = $this->centerLogoDataUri($certificate->center_logo_url_snapshot);
        $locale = $certificate->locale_snapshot ?? 'en';
        $arabic = $locale === 'ar';
        $labels = match ($locale) {
            'fr' => [
                'award' => 'Certificat de réussite', 'awarded_to' => 'est décerné à',
                'completion' => 'pour avoir terminé avec succès le cours', 'issued' => 'Délivré le',
                'number' => 'Numéro du certificat', 'verify' => 'Vérifier ce certificat',
                'signatory' => 'Signature autorisée',
            ],
            'ar' => [
                'award' => 'شهادة إتمام', 'awarded_to' => 'تُمنح هذه الشهادة إلى',
                'completion' => 'لإتمام الدورة بنجاح', 'issued' => 'تاريخ الإصدار',
                'number' => 'رقم الشهادة', 'verify' => 'تحقق من الشهادة',
                'signatory' => 'الموقّع المعتمد',
            ],
            default => [
                'award' => 'Certificate of Achievement', 'awarded_to' => 'This certificate is awarded to',
                'completion' => 'for successfully completing the course', 'issued' => 'Issued',
                'number' => 'Certificate number', 'verify' => 'Verify this certificate',
                'signatory' => 'Authorized signatory',
            ],
        };
        $direction = $arabic ? 'rtl' : 'ltr';
        $studentFontSize = mb_strlen($certificate->student_name_snapshot) > 64 ? 10 : (mb_strlen($certificate->student_name_snapshot) > 34 ? 14 : 25);
        $courseFontSize = mb_strlen($certificate->course_title_snapshot) > 90 ? 9 : (mb_strlen($certificate->course_title_snapshot) > 50 ? 12 : 18);
        $statement = $certificate->completion_statement_snapshot
            ?: ($arabic ? 'استوفى متطلبات الدورة والاختبار النهائي.' : ($locale === 'fr' ? 'Les exigences du cours et de l’examen final ont été satisfaites.' : 'Course requirements and final examination completed.'));
        $issueDate = $certificate->issued_at->locale($locale)->translatedFormat('j F Y');
        $html = view('certificates.course-completion', compact(
            'certificate', 'direction', 'labels', 'locale', 'logo', 'qrCode', 'studentFontSize', 'courseFontSize', 'statement', 'issueDate'
        ))->render();

        $tempDir = storage_path('framework/cache/mpdf');
        if (! is_dir($tempDir)) {
            mkdir($tempDir, 0775, true);
        }
        $pdf = new Mpdf([
            'mode' => 'utf-8',
            'format' => 'A4-L',
            'default_font' => 'dejavusans',
            'autoScriptToLang' => true,
            'autoLangToFont' => true,
            'useSubstitutions' => true,
            'tempDir' => $tempDir,
        ]);
        $pdf->WriteHTML($html);

        return $pdf->Output('', 'S');
    }

    private function centerLogoDataUri(?string $logoUrl): ?string
    {
        if (! $logoUrl) {
            return null;
        }

        $path = parse_url($logoUrl, PHP_URL_PATH);
        if (! is_string($path) || ! str_contains($path, '/storage/')) {
            return null;
        }
        $storageKey = ltrim(substr($path, strpos($path, '/storage/') + strlen('/storage/')), '/');
        if ($storageKey === '' || str_contains($storageKey, '..')) {
            return null;
        }
        $disk = Storage::disk('public');
        if (! $disk->exists($storageKey)) {
            return null;
        }
        $contents = $disk->get($storageKey);
        if (strlen($contents) > 1_000_000) {
            return null;
        }
        $mime = (new \finfo(FILEINFO_MIME_TYPE))->buffer($contents);
        if (! in_array($mime, ['image/png', 'image/jpeg'], true)) {
            return null;
        }

        return 'data:'.$mime.';base64,'.base64_encode($contents);
    }
}
