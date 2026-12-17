# Changelog

## 2.0.1

- Use effective survey settings for inherited assessment mode and anonymity. Anonymous submissions exclude participant lookups and token fields.
- Test inherited options, UTF-8 text, empty choices, ranked items and the resulting assessment total.

## 2.0.0 (2026-12-17)

AutoWebhook now supports the response formats of LimeSurvey 6 and 7. The plugin name and stored settings remain compatible with 1.x.

### Changes

- Map answers to question codes using the response language. Convert LimeSurvey 7 ranking data to numbered fields.
- Calculate assessment scores for subquestions, multiple choice and dual scales.
- Skip participant lookups for anonymous surveys and omit the response token.
- Stop delivery when ranking data is malformed or the required response map is missing.
- Exercise both formats with synthetic responses and a simulated HTTP receiver.

### Upgrading

Review score-based workflow conditions and field mappings before enabling delivery. An existing survey without an explicit toggle inherits the global webhook behavior. Test with a separate receiver before connecting production workflows.
