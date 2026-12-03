<?php

namespace App\Services\Learning;

use App\Models\Certificate;
use Illuminate\Support\Facades\Storage;

class CourseCertificatePdfService
{
    public function privatePath(Certificate $certificate): string
    {
        $relativePath = 'certificates/'.$certificate->id.'.pdf';
        $disk = Storage::disk('local');
        if (! $disk->exists($relativePath)) {
            $disk->put($relativePath, $this->generate($certificate));
        }

        return $disk->path($relativePath);
    }

    private function generate(Certificate $certificate): string
    {
        $verifyUrl = rtrim((string) config('app.frontend_url'), '/').'/certificates/verify/'.$certificate->verification_token;
        $lines = [
            [50, 525, 12, $certificate->center_name_snapshot],
            [50, 465, 28, $certificate->certificate_title_snapshot],
            [50, 420, 15, 'This certificate is awarded to'],
            [50, 370, 30, $certificate->student_name_snapshot],
            [50, 320, 16, 'for successful completion of'],
            [50, 275, 23, $certificate->course_title_snapshot],
            [50, 225, 12, $certificate->completion_statement_snapshot ?? 'Course requirements and final examination completed.'],
            [50, 155, 12, 'Issued '.$certificate->issued_at->format('F j, Y')],
            [50, 120, 11, 'Certificate number: '.$certificate->certificate_number],
            [50, 84, 9, 'Verify: '.$verifyUrl],
        ];
        if ($certificate->signatory_name_snapshot) {
            $lines[] = [570, 155, 12, $certificate->signatory_name_snapshot];
            $lines[] = [570, 135, 10, $certificate->signatory_title_snapshot ?? 'Authorized signatory'];
        }

        $content = "q 0.08 0.20 0.31 RG 3 w 22 22 798 551 re S Q\n";
        $content .= "q 0.08 0.54 0.53 RG 1.2 w 32 32 778 531 re S Q\n";
        foreach ($lines as [$x, $y, $size, $value]) {
            $encodedValue = iconv('UTF-8', 'Windows-1252//TRANSLIT', (string) $value);
            $encoded = str_replace(['\\', '(', ')', "\r", "\n"], ['\\\\', '\\(', '\\)', ' ', ' '], $encodedValue === false ? '' : $encodedValue);
            $content .= sprintf("BT /F1 %d Tf %d %d Td (%s) Tj ET\n", $size, $x, $y, $encoded);
        }

        $objects = [
            '<< /Type /Catalog /Pages 2 0 R >>',
            '<< /Type /Pages /Kids [3 0 R] /Count 1 >>',
            '<< /Type /Page /Parent 2 0 R /MediaBox [0 0 842 595] /Resources << /Font << /F1 4 0 R >> >> /Contents 5 0 R >>',
            '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica /Encoding /WinAnsiEncoding >>',
            '<< /Length '.strlen($content).">>\nstream\n".$content.'endstream',
        ];
        $pdf = "%PDF-1.4\n%\xE2\xE3\xCF\xD3\n";
        $offsets = [0];
        foreach ($objects as $index => $object) {
            $offsets[] = strlen($pdf);
            $pdf .= ($index + 1)." 0 obj\n".$object."\nendobj\n";
        }
        $xrefOffset = strlen($pdf);
        $pdf .= "xref\n0 ".(count($objects) + 1)."\n0000000000 65535 f \n";
        foreach (array_slice($offsets, 1) as $offset) {
            $pdf .= sprintf("%010d 00000 n \n", $offset);
        }
        $pdf .= "trailer\n<< /Size ".(count($objects) + 1)." /Root 1 0 R >>\nstartxref\n{$xrefOffset}\n%%EOF";

        return $pdf;
    }
}
