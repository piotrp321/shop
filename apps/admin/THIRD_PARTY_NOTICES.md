# Third-party notices (apps/admin)

## Hanken Grotesk (font)

The panel serves the Hanken Grotesk variable font (weights 400-700, version 3.013 of the font) from files in the
repository (`src/assets/fonts/`, declared in `src/styles/tokens.css`); nothing is fetched from a font host. The files
come from the Google Fonts CSS API, requested at
`https://fonts.googleapis.com/css2?family=Hanken+Grotesk:wght@400..700` (download from `fonts.gstatic.com`, release
`v12`), and are renamed:

The login theme of Keycloak (`infra/keycloak/themes/worf-panel/login/resources/fonts/`) carries byte-identical copies of the same two files.

| File | Subset | Source address | SHA-256 | Use |
|---|---|---|---|---|
| `src/assets/fonts/hanken-grotesk-latin-wght.woff2` | `latin` | `https://fonts.gstatic.com/s/hankengrotesk/v12/ieVn2YZDLWuGJpnzaiwFXS9tYtpd59CxCis4.woff2` | `1f21c6eaa0000f3329cfcfac966b43d5bebf5aa610303e33294ac31bc6f4bb59` | Basic Latin and punctuation (including „ó” and digits) |
| `src/assets/fonts/hanken-grotesk-latin-ext-wght.woff2` | `latin-ext` | `https://fonts.gstatic.com/s/hankengrotesk/v12/ieVn2YZDLWuGJpnzaiwFXS9tYtpT59CxCis4UvI.woff2` | `a1376a563717f1efa2f5286ab23da2b61ae8dec827a77b97adfa01cad4ec4ee2` | Polish letters „ąćęłńśźż” and other Latin Extended |

Licence: SIL Open Font License 1.1, full text below.

```text
Copyright 2021 The Hanken Grotesk Project Authors (https://github.com/marcologous/hanken-grotesk)

This Font Software is licensed under the SIL Open Font License, Version 1.1.
This license is copied below, and is also available with a FAQ at:
http://scripts.sil.org/OFL


-----------------------------------------------------------
SIL OPEN FONT LICENSE Version 1.1 - 26 February 2007
-----------------------------------------------------------

PREAMBLE
The goals of the Open Font License (OFL) are to stimulate worldwide
development of collaborative font projects, to support the font creation
efforts of academic and linguistic communities, and to provide a free and
open framework in which fonts may be shared and improved in partnership
with others.

The OFL allows the licensed fonts to be used, studied, modified and
redistributed freely as long as they are not sold by themselves. The
fonts, including any derivative works, can be bundled, embedded,
redistributed and/or sold with any software provided that any reserved
names are not used by derivative works. The fonts and derivatives,
however, cannot be released under any other type of license. The
requirement for fonts to remain under this license does not apply
to any document created using the fonts or their derivatives.

DEFINITIONS
"Font Software" refers to the set of files released by the Copyright
Holder(s) under this license and clearly marked as such. This may
include source files, build scripts and documentation.

"Reserved Font Name" refers to any names specified as such after the
copyright statement(s).

"Original Version" refers to the collection of Font Software components as
distributed by the Copyright Holder(s).

"Modified Version" refers to any derivative made by adding to, deleting,
or substituting -- in part or in whole -- any of the components of the
Original Version, by changing formats or by porting the Font Software to a
new environment.

"Author" refers to any designer, engineer, programmer, technical
writer or other person who contributed to the Font Software.

PERMISSION & CONDITIONS
Permission is hereby granted, free of charge, to any person obtaining
a copy of the Font Software, to use, study, copy, merge, embed, modify,
redistribute, and sell modified and unmodified copies of the Font
Software, subject to the following conditions:

1) Neither the Font Software nor any of its individual components,
in Original or Modified Versions, may be sold by itself.

2) Original or Modified Versions of the Font Software may be bundled,
redistributed and/or sold with any software, provided that each copy
contains the above copyright notice and this license. These can be
included either as stand-alone text files, human-readable headers or
in the appropriate machine-readable metadata fields within text or
binary files as long as those fields can be easily viewed by the user.

3) No Modified Version of the Font Software may use the Reserved Font
Name(s) unless explicit written permission is granted by the corresponding
Copyright Holder. This restriction only applies to the primary font name as
presented to the users.

4) The name(s) of the Copyright Holder(s) or the Author(s) of the Font
Software shall not be used to promote, endorse or advertise any
Modified Version, except to acknowledge the contribution(s) of the
Copyright Holder(s) and the Author(s) or with their explicit written
permission.

5) The Font Software, modified or unmodified, in part or in whole,
must be distributed entirely under this license, and must not be
distributed under any other license. The requirement for fonts to
remain under this license does not apply to any document created
using the Font Software.

TERMINATION
This license becomes null and void if any of the above conditions are
not met.

DISCLAIMER
THE FONT SOFTWARE IS PROVIDED "AS IS", WITHOUT WARRANTY OF ANY KIND,
EXPRESS OR IMPLIED, INCLUDING BUT NOT LIMITED TO ANY WARRANTIES OF
MERCHANTABILITY, FITNESS FOR A PARTICULAR PURPOSE AND NONINFRINGEMENT
OF COPYRIGHT, PATENT, TRADEMARK, OR OTHER RIGHT. IN NO EVENT SHALL THE
COPYRIGHT HOLDER BE LIABLE FOR ANY CLAIM, DAMAGES OR OTHER LIABILITY,
INCLUDING ANY GENERAL, SPECIAL, INDIRECT, INCIDENTAL, OR CONSEQUENTIAL
DAMAGES, WHETHER IN AN ACTION OF CONTRACT, TORT OR OTHERWISE, ARISING
FROM, OUT OF THE USE OR INABILITY TO USE THE FONT SOFTWARE OR FROM
OTHER DEALINGS IN THE FONT SOFTWARE.
```

## Login pages of Keycloak (`infra/keycloak/themes/worf-panel/login/`)

### Photo

| File | Source address | Author | Licence | SHA-256 of the file |
|---|---|---|---|---|
| `resources/img/auth-photo.webp` | `https://commons.wikimedia.org/wiki/File:Handing_a_package_over_for_delivery.jpg` (original `https://upload.wikimedia.org/wikipedia/commons/5/56/Handing_a_package_over_for_delivery.jpg`, SHA-1 of the original `2e3c9cda568a97ed038458adcc8726fa5d0c290d`) | Meanwell Packaging (2022, via Flickr `https://www.flickr.com/photos/195311218@N08/52176868869/`) | CC BY 2.0, `https://creativecommons.org/licenses/by/2.0/` | `53b8f94fc520c3836e79540cc1c385915e81f3ee1537ead50414e57db4eeb411` |

The file is the original scaled down to 1500 px of width and saved as WebP (quality 86, about 66 KB); a dark gradient is laid over it in
the CSS. The photo is shown on the right of the card of the login pages.

### Icons

The icons of the fields (user, mail, lock, shield) in `field.ftl` are paths of Tabler Icons (MIT licence, Copyright (c) 2020-2024 Pawel
Kuna, `https://github.com/tabler/tabler-icons`), inlined as SVG. `resources/img/favicon.svg` is the favicon of the panel
(`public/favicon.svg`), `resources/img/auth-bg.svg` a drawing of our own.
