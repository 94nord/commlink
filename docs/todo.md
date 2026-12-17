# Todo

Things decided to come back to. Remove an item once it is done or dropped.

- **Revisit and restructure Invitationer.** Shelved 2026-12-17 in favour of
  sager, tags and udsendelser (`docs/cases-plan.md`). Built through slice 7
  of `docs/invitations-plan.md` and still a module behind
  `Module::Invitations`, but not extended further. When it comes back:
  restructure it, most likely as a layer on a sag (an invitation sent to a
  sag's customer, its booking on the sag), and with whatever improvements
  the first customer's use has shown. Overlaps to settle then: its sending
  path and template rendering against udsendelser, and its recipients
  against tags and sager.
