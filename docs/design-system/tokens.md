# Design tokens

Design read: <YYYY-MM-DD>, <what was read: Pencil file and frames>

The inventory of the project's tokens: what `tokens.css` defines, where the value comes from in the design, and why it differs from the kit's neutral default. A token the design does not set keeps the neutral value and its row says "neutral, not in the design". The
`esoul-design-system` skill fills it from the design; a person reviews it. The rules are in the guideline `package/design-system` (`frontend.md`, "Design tokens").

## Primitives

The palette and the scales `tokens.css` defines first, one row per primitive. Semantic tokens read them; components never do.

| Token | Value (light / dark) | Design source | Change and reason |
| ----- | -------------------- | ------------- | ----------------- |

## Semantic tokens

One row per semantic token in `tokens.css`: the design's value, or the neutral value with "neutral, not in the design" in the design source.

| Token | Value (light / dark) | Design source | Change and reason |
| ----- | -------------------- | ------------- | ----------------- |

## Component tokens

One row per component token in `tokens.css` (`--button-padding-inline`): the design's value, or the neutral semantic default with "neutral, not in the design" in the design source.

| Token | Value (light / dark) | Design source | Change and reason |
| ----- | -------------------- | ------------- | ----------------- |

## Deviations

A visual deviation from the design, with the client's approval.

| Deviation | Reason | Client approval |
| --------- | ------ | --------------- |
