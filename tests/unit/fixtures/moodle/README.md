# Moodle XML test files

Test files of Moodle itself (https://github.com/moodle/moodle, branch `MOODLE_405_STABLE`,
GPL-3.0-or-later), unchanged, used by `tests/unit/DeckMoodleTest.php` and `DeckExchangeTest.php`:

- `format_xml_*.xml` from `question/format/xml/tests/fixtures/`
- `qtype_<type>.xml` from `question/type/<type>/tests/fixtures/testquestion.moodle.xml`
  (`qtype_ordering.xml`: `question/type/ordering/tests/fixtures/testexport.moodle.xml`, a single
  `<question>` there, wrapped here in `<?xml …?><quiz>…</quiz>` as Moodle's export writes it)
