<!--
Jagua release template.
Title: "Version {{VERSION}}", for example "Version 4.1.0" or "Version 5.0.0-alpha1".
Sections per release type:
  major (X.0.0): every section.
  minor (4.Y.0): drop "Who must act" if nothing breaks, "Breaking changes" and "Support".
  patch (4.0.Z): keep the summary, "Bug fixes", "Security" when there is one, "Install" and "Links".
  pre-release: add the pre-release line, mark the GitHub release as a pre-release.
Drop every section that has no entry. Never leave a heading with nothing under it.
Every claim must come from CHANGELOG.md, UPGRADING.md or README.md.
Use absolute URLs only: the body also shows in notification emails and outside GitHub.
Use the tag in every link (blob/v{{VERSION}}/...), never master.
No em-dash: write ";" or a new sentence. Short sentences, active voice.
-->

<!-- Pre-release only. Delete otherwise. -->
> **Pre-release.** {{VERSION}} is for testing. Do not use it in production.
> Report problems at https://github.com/matecat/jagua/issues.

<!-- One to three sentences: what this release is, the release type, and who must do something. -->
{{SUMMARY}}

<!-- Major, or a minor with behavior changes. Who must act, and the one command or step they need. -->
## ⚠️ Who must act

{{WHO_MUST_ACT}}

<!-- Major and minor. Three to six items, one or two lines each. The changes a user cares about most. -->
## ✨ Highlights

- **{{HIGHLIGHT_TITLE}}.** {{HIGHLIGHT_TEXT}}

<!-- Major only. One line per change, each linked to its UPGRADING.md section:
     https://github.com/matecat/jagua/blob/v{{VERSION}}/UPGRADING.md#{{ANCHOR}}
     Anchor: the heading in lower case, spaces as "-", punctuation removed ("3.x to 4.0.0" gives "3x-to-400"). -->
## 💥 Breaking changes

- {{BREAKING_CHANGE}}. [Upgrade notes](https://github.com/matecat/jagua/blob/v{{VERSION}}/UPGRADING.md#{{ANCHOR}})

<!-- Minor and major. Changes to valid behavior that are not breaking API changes. -->
## 🔁 Behavior changes

- {{BEHAVIOR_CHANGE}}

<!-- Any release with a security fix. Say what an attacker could do before and what changed.
     Link the advisory or issue. -->
## 🔒 Security

- {{SECURITY_FIX}}

<!-- Patch and minor. One line per fix: what was wrong, what happens now. -->
## 🐛 Bug fixes

- {{BUG_FIX}}

<!-- Any release that deprecates something. Name the replacement and the version that removes it. -->
## 🗑️ Deprecated

- {{DEPRECATION}}

## 📦 Install

Requires PHP {{PHP_VERSION}} or later.

```bash
composer require matecat/jagua:^{{MAJOR}}.{{MINOR}}
```

<!-- Major only, or when the supported versions table in README.md changes. Copy the table rows. -->
## 🛟 Support

{{SUPPORT_STATUS}}

## 🔗 Links

- **Full changelog**: https://github.com/matecat/jagua/blob/v{{VERSION}}/CHANGELOG.md
- **Upgrade guide**: https://github.com/matecat/jagua/blob/v{{VERSION}}/UPGRADING.md
- **Documentation**: https://github.com/matecat/jagua/blob/v{{VERSION}}/README.md#documentation
- **Compare**: https://github.com/matecat/jagua/compare/v{{PREVIOUS_VERSION}}...v{{VERSION}}
