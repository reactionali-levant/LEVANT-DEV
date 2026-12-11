# Skills — conventions

Skills under this directory scope context to narrow domains. Only the `description` field is always loaded; the body loads when the skill triggers. Treat description tokens as always-on cost, body tokens as conditional cost.

## Hard rules

1. **Name:** lowercase, hyphen-separated, prefixed `platform-`. Narrow domain, not a broad topic.
2. **Description field** (frontmatter) follows this shape:
   ```
   Use this skill when <specific trigger conditions>.
   Covers <exact scope — list the things inside>.
   Do NOT use for <adjacent things this skill does NOT cover — redirect to sibling skills>.
   ```
   60–200 words. Always include at least one explicit `Do NOT use for…` redirect.
3. **Body length:** 150–500 lines. Over 500 → split. Under 100 → probably unnecessary as its own skill.
4. **Body structure:** Scope → Key Conventions → Common Tasks → Gotchas → Related Files → Out of Scope.
5. **No marketing language.** Ban: *powerful, comprehensive, robust, seamless, easily, best-in-class.* Describe scope, not value.
6. **Verify before you document.** If a pattern isn't in the code, mark it `planned` — don't document a phantom convention.
7. **No duplication across skills.** If content fits in two, pick a home and have the other reference it.

## Description grading rubric

Before merging a new skill, grade its description.

### Grade A
Names specific paths, concepts, and sibling skills. Reader can decide in one glance whether to load it.

### Grade C — reject
Vague scope, no redirects.

### Grade F — reject
Useless. Triggers on everything.

## Extend vs. create new

Ask in order:
1. Does an existing skill already cover this? → extend it.
2. Is the new concern **orthogonal** to every existing skill (distinct failure mode, distinct file set, distinct vocabulary)? → new skill.
3. Would adding it to an existing skill make it load too much unrelated content? → new skill.
4. Otherwise → extend.

## Bilingual context

Skill bodies are English. Arabic appears only inside example strings — the project's user-facing copy is Arabic. Comments inside examples follow the codebase's existing convention.

## When a skill becomes stale

Update it in the same PR that changes the code, OR move it to `.claude/archive/<date>/`. Don't let it rot in place.
