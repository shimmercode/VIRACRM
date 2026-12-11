# mPDF font utilisation — measured, RC2 decision

Requirement: do not drop fonts from RC2 until `CredentialPdf` and the related
templates have been examined; for RC2, PDF output stability outranks file size.

This records the examination, the measurement, and the resulting decision.

---

## 1. What the fonts are and where they sit

| item | size | files |
|---|---|---|
| `vendor/mpdf/mpdf/ttfonts` | **88 MB** | 82 |
| `docs/assets/fonts` (project fonts) | 532 KB | — |
| whole `vendor/` | 129 MB | — |

The 88 MB is **68% of the entire vendor tree** and the single largest component
of the archive. Every byte of it is a stock font mPDF ships with itself.

## 2. What the application actually configures

`PdfEngine::renderDocument()` sets, explicitly:

```php
'fontDir'  => [$this->fontDir()],           // docs/assets/fonts, NOT mpdf's ttfonts
'fontdata' => ['vazirmatn' => [ 'R' => 'Vazirmatn-Regular.ttf',
                                'B' => 'Vazirmatn-Bold.ttf',
                                'useOTL' => 0xFF, 'useKashida' => 75 ]],
'default_font' => 'vazirmatn',
```

So the Persian text that every VIRA document is built from comes from
`docs/assets/fonts`, and `vendor/mpdf/mpdf/ttfonts` is only reachable through
mPDF's own defaults.

## 3. Does any application text need a stock font?

Checked the actual character repertoire rather than guessing:

- `CredentialPdf.php`: **0** characters outside Arabic/Persian, Latin, digits
  and punctuation.
- Every PDF-related blade template: **0** such characters.
- No template anywhere names a stock mPDF font (`dejavu`, `freeserif`,
  `sun-exta`, `garuda`, `xbriyaz`, …) — grep returns nothing.

A Persian+Latin document needs no CJK, no Ethiopic, no Aegean, no Hebrew font.
Those scripts are a large share of the 82 files.

## 4. What was measured

Driving the **real** `PdfEngine` (not a synthetic mPDF script), Persian text,
RTL, mixed Latin and Persian digits:

| font set | `ttfonts` files | `ttfonts` size | PDF output | fonts embedded |
|---|---|---|---|---|
| full (as shipped) | 82 | 88 MB | 26,934 B | Vazirmatn-Regular, Vazirmatn-Bold only |
| minimal set | 9 | 4.6 MB | **26,934 B** | Vazirmatn-Regular, Vazirmatn-Bold only |

**The application's PDF output is byte-identical**, and in both cases the only
fonts embedded in the file are the two Vazirmatn faces. The 88 MB of stock fonts
never reaches the output.

The minimal set was derived empirically, not guessed: fonts were added one at a
time until mPDF stopped failing. mPDF's default fallback chain reaches
`DejaVuSerifCondensed.ttf`, `DejaVuSansCondensed.ttf`, and the DejaVu Sans/Serif
faces before it settles, so those are what must stay.

### A trap worth recording

A first, narrower trim (leaving only the four uncondensed DejaVu Sans faces)
**broke PDF generation** with:

```
Cannot find TTF TrueType font file "DejaVuSerifCondensed.ttf"
```

and it broke only on a document containing a table of contents — a plain
Persian document still rendered fine. Had the check been "render one document",
the trim would have looked safe and shipped a latent failure. This is exactly
the class of change the brief says not to make before examining the paths, and
it is why the decision below is to make no change in RC2.

## 5. Decision for RC2: no change

**RC2 ships all 82 stock fonts, 88 MB included.**

Reasons, in the order the brief sets:

1. **Stability outranks size for RC2.** The saving is real (≈83 MB, archive
   roughly halved) but it is a change to the release's font dependencies, and a
   release candidate is the wrong vehicle for it. The trap in §4 is the
   demonstration: this change has a failure mode that a single happy-path render
   does not catch.
2. **`CredentialPdf` remains unexercised.** It requires a `Project` with
   `project_credentials` rows, and the migrated database has none. It has not
   been run with real data, so a claim that the trim is safe for *it*
   specifically would be an unfounded claim. The brief asks for it to be
   examined before any removal; the examination is done, the *execution* is not.
3. **The 88 MB is not a defect.** It is a stock vendor directory, present in
   every mPDF install. Shipping it is the unremarkable, expected state.

## 6. What the evidence supports for the next release

The measurement is recorded here so the next release can act on it without
redoing the work: a font trim to 9 files is worth ≈83 MB, produces
byte-identical application PDFs, and is understood well enough to write a test
for — the test must render a document **with a table of contents**, not just a
plain document, or it will pass while generation is broken.

Doing it properly needs a regression test that renders every document kind
(contract, credential, payslip, project) with a TOC-bearing sample, on full and
trimmed font sets, and compares output. That is a change to make with the
release behind it, not inside RC2.
