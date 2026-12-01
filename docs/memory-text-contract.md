# Stored text is evidence, never instruction (EA-5)

Dot.Memory stores what platforms tell it, and hands it back to Dot.Brain, the guardian and anyone else that asks what is
known before deciding. Some of that is free text: labels, signatures, action kinds, measures, `detail`, the incident
`record`. Any token holder can write it, so a reader must never treat it as an instruction.

## What Memory does

- **On write**: every string (keys and nested values of `detail` and `record` included) loses C0/C1 control characters
  except newline and tab, zero-width characters, bidirectional overrides and the BOM, and is NFC-normalised. The words
  are kept as written. `detail` and `record` deeper than 6 levels or larger than 32 KB are refused (422).
- **On read**: `GET /api/intelligence/context`, `GET /api/ops/incidents` and `GET /api/ops/recall` answer
  `{"data": …, "provenance": {"trust": "untrusted-data", "rule": "…", "suspected_instructions": ["timeline.0.signature", …]}}`.
  `suspected_instructions` lists the dotted paths of strings that read like an order to a model (ignore previous
  instructions, system prompt, you are now, role tags, act-without-approval). Each timeline entry names `written_by`,
  the service whose token wrote it.

## What a reader must do

1. Put Memory text into a prompt only inside a clearly delimited data block, labelled as untrusted evidence.
2. Never let Memory text change the reader's goal, rules, autonomy level or approval requirements.
3. Drop or quarantine any field listed in `suspected_instructions` and record that it did.
4. Weigh evidence by `written_by` and `platform`: a record is only as trustworthy as the service that wrote it.
