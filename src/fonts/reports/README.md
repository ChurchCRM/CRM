# Report fonts

- **ChurchCRM Hangul Regular** is a static weight-400 subset of [Noto Sans CJK KR 2.004](https://github.com/notofonts/noto-cjk/blob/Sans2.004/Sans/Variable/TTF/NotoSansCJKkr-VF.ttf). It carries Latin-1, CJK punctuation, and the full Hangul syllable and Jamo ranges. mPDF's Sun-ExtA fallback supplies Hanja.
- **Noto Sans Egyptian Hieroglyphs Regular** is the unmodified [Google Fonts build](https://github.com/google/fonts/blob/fed374d07952f01c209f2c3986a5eb377cc29b8f/ofl/notosansegyptianhieroglyphs/NotoSansEgyptianHieroglyphs-Regular.ttf).

Both fonts use the SIL Open Font License 1.1. The corresponding license files accompany the fonts.

To regenerate the Hangul subset with FontTools 4.60.2:

```sh
pyftsubset NotoSansCJKkr-VF.ttf \
  --unicodes='U+0000-00FF,U+0300-036F,U+1100-11FF,U+3000-303F,U+3130-318F,U+A960-A97F,U+AC00-D7FF,U+F907,U+FE47-FE48,U+FFA0-FFDC' \
  --layout-features='*' --no-recalc-timestamp \
  --name-IDs='*' --name-legacy --name-languages='*' --output-file=Hangul-VF.ttf
fonttools varLib.instancer Hangul-VF.ttf wght=400 -o Hangul-Static.ttf
pyftsubset Hangul-Static.ttf --unicodes='*' \
  --layout-features='ccmp,ljmo,vjmo,tjmo,kern,mark,mkmk' --no-recalc-timestamp \
  --name-IDs='*' --name-legacy --name-languages='*' --output-file=Hangul-Report-Static.ttf
```

In the static font's name table, set IDs 1, 2, 3, 4 and 6 to `ChurchCRM Hangul`, `Regular`, `ChurchCRM Hangul Regular 2.004`, `ChurchCRM Hangul Regular` and `ChurchCRMHangul-Regular` in every record. Drop IDs 16, 17, 18, 20, 21, 22 and 25. Save as `ChurchCRMHangul-Regular.ttf` with the original timestamp.
