<?php

declare(strict_types=1);

namespace App;

use App\Domain\InntektsmeldingPdf;
use App\Domain\NameResolver;
use App\Domain\PathResolver;
use App\Log\ImportLog;
use App\Log\Logger;
use App\Source\RawDoc;
use App\Source\Source;
use App\Storage\ArchiveWriter;
use App\Storage\StateStore;

final class Archiver
{
    /** @param Source[] $sources */
    public function __construct(
        private readonly array $sources,
        private readonly StateStore $state,
        private readonly NameResolver $names,
        private readonly PathResolver $paths,
        private readonly ArchiveWriter $writer,
        private readonly InntektsmeldingPdf $imPdf,
        private readonly ImportLog $log,
        private readonly Logger $logger,
    ) {}

    /** @param string[] $orgNumbers */
    public function run(array $orgNumbers): int
    {
        $failures = 0;

        foreach ($this->sources as $source) {
            foreach ($orgNumbers as $orgnr) {
                try {
                    $this->runSourceForOrg($source, $orgnr);
                } catch (\Throwable $e) {
                    $this->logger->error(
                        "source {$source->id()} org {$orgnr} failed: {$e->getMessage()}"
                    );
                    $failures++;
                }
            }
        }

        return $failures;
    }

    public function runSourceForOrg(Source $s, string $orgnr): void
    {
        $s->fetchNew(
            $orgnr,
            $this->state,
            fn(RawDoc $d) => $this->archive($d, $orgnr),
            fn(array $fnrs) => $this->names->prefetch($fnrs),
        );
    }

    private function archive(RawDoc $d, string $orgnr): void
    {
        // Step 1: Learn name from sykmelding (before dedup check so we always learn)
        if ($d->docType === 'sykmelding') {
            $this->names->learnFromSykmelding($d->json);
        }

        // Step 2: Skip if already seen with the same statusKey
        if ($this->state->seen($d->sourceId, $d->docType, $d->id, $d->statusKey)) {
            return;
        }

        // Step 3: HR archives PDFs only. Inntektsmeldinger get a rendered PDF; other documents need
        // NAV's PDF. Without one the document is not archived (and stays unrecorded).
        if ($d->docType !== 'inntektsmelding' && $d->pdfBytes === null) {
            $this->logger->warning("{$d->sourceId}/{$d->docType} {$d->id} has no PDF; not archived");
            return;
        }

        // Step 4: Resolve the name (file name surname first, PDF given name first) and file target
        $name     = $this->names->nameForFnr($d->fnr);
        $nameSlug = $name->slug;
        $target   = $this->paths->target($d, $nameSlug);
        // A short ID can (very rarely) give the name of another document's file: then use the full ID.
        $path = $this->writer->pathFor($target['dir'], $target['basename'], 'pdf');
        if ($this->state->filepathTakenByAnother($path, $d->id)) {
            $target = $this->paths->target($d, $nameSlug, fullId: true);
        }

        // Step 5: Write the PDF
        $pdf = $d->pdfBytes ?? $this->imPdf->render($d, $name->display);
        $pdfPath = $this->writer->write($target['dir'], $target['basename'], 'pdf', $pdf);

        // Step 6: Record as seen
        $this->state->record($d->sourceId, $d->docType, $d->id, $d->statusKey, $pdfPath);

        // Step 7: Append to import log for the correct year
        if (preg_match('~/NAV (\d{4})/~', $target['dir'], $m)) {
            $year = (int) $m[1];
            $this->log->appended(
                $year,
                "Archived {$d->sourceId}/{$d->docType} {$orgnr}/{$d->id} as {$pdfPath}",
            );
        }
    }
}
