# From a CV to a personal learning path

Product specification · Revised after product review

## Product promise

A developer brings a CV and a goal. They leave with an exercise they can start today, an explanation of why it fits their experience, and a way to pick up where they left off.

Our reference learner has built REST APIs with Django and SQL and wants to build a task API in Laravel. Their API experience should shorten the path. They still need practice expressing those ideas in PHP and Laravel. A learner who has only consumed APIs might choose the same goal and need a different first exercise.

## The learner's journey

### 1. Review the profile extracted from a CV

Uploading a CV produces an editable draft. The learner sees skills matched to the supplied catalog, any suggested levels, and relevant experience. They can correct a match, remove it or add something the parser missed. A mention alone leaves proficiency unconfirmed. The learner can supply a level or leave it unknown.

The learner can continue directly to goal selection with the extracted draft. Corrections are available immediately and later. Moving on saves the draft to the learner's account and leaves unreviewed levels unknown. Ask about experience only when the answer would change a learning step. If a document is unreadable or yields no matches, the learner can retry or enter skills manually. Returning learners can reopen their profile and saved goal.

### 2. Choose what to learn

The primary action after CV import is **Choose skills I want to learn**. A catalog selection can express either **I know this** or **I want to learn this**. Someone who already uses a skill can also choose it as a target.

A second action, **Describe my goal**, accepts a role, project or new stack in everyday language. Both routes lead to an observable outcome. “I want to learn Laravel” gets one editable suggestion, such as “Build a Laravel API that lists tasks and accepts a new task.” A learner who already wrote that outcome goes straight to the gap preview. A role goal can keep its longer-term ambition and use a first milestone the learner can demonstrate.

Show the outcome above the editable gap. The learner confirms them together when they choose **Build my path**. Save the original goal, the agreed outcome and its scope so they can revisit them. If LLM interpretation fails, keep the learner's text and let them write the outcome and choose the skills themselves.

**Missing catalog entry.** A learner can propose a skill for either list. A learning target is usable immediately as a private, pending target, even when it is the only skill in the goal. The learner describes what they want to accomplish and can start an exercise for that outcome. If a skill has no catalog relationships yet, show that fact and base the initial exercise on the stated outcome.

Approval links the proposal to a new or existing catalog entry and places it once in the requester's chosen list. A learning target adds no claim of proficiency. Declining a catalog entry shows the reviewer’s reason and leaves the learner free to rename or remove their private item. Review decisions preserve completed exercises. If a match changes the proposed learning path, preview the revision before applying it.

### 3. Review the skill gap

Start with the actions required by the agreed outcome. For each one, identify a relevant catalog skill and describe the expected performance. Following a worked example may be enough for an introductory goal. Independently building the endpoint requires the learner to define the route and return JSON on their own. The supplied graph helps find candidate skills. Include each requirement for a reason grounded in the outcome. For example, SQL becomes relevant when the goal includes storing tasks in a relational database and querying them with SQL.

Compare each requirement with the learner's evidence. Show what carries over, what needs practice, and what remains uncertain. For example, having built a Django endpoint supports skipping an introduction to requests and responses. It leaves the Laravel routing exercise in place. Let the learner verify or correct the experience behind a proposed skip. If HTTP experience is unclear and would change the first exercise, ask “Have you implemented an endpoint yourself?” The learner can skip the question and start with an optional introductory exercise. Unknown levels on unrelated skills need no input.

| What the learner says | What the product changes |
|---|---|
| “I already know PHP.” | Update PHP in the profile at the level the learner confirms and recalculate the gap. |
| “Database access is outside this project's scope.” | Remove that requirement from this goal. |
| “I also want to learn automated testing.” | Add the selected target skill and show how the gap changes. |

If the profile already covers the outcome, show the evidence for coverage and offer to refine the goal. If a learner removes a skill essential to their chosen outcome, show which part of the outcome that affects and let them narrow it or restore the skill.

### 4. Turn the gap into exercises

Each step names the skill, an exercise, why it comes at this point, an estimated duration, and an observable completion criterion. Show the first actionable step and the total estimated time.

For the same task API goal, a developer who has built a Django API can skip the introductory HTTP exercise and start with “20 minutes · Port a list endpoint you have written before. Create GET /tasks in Laravel. You are done when a request returns two example tasks as JSON.” Someone who has only consumed APIs starts by calling a sample endpoint and identifying the request method, status and JSON body before implementing their first route. Explain the choice using the learner's experience and show what prior practice counted toward the goal.

The LLM adapts exercises and explanations using the confirmed experience, goal and gap. Suggestions respect edits the learner made. If the model times out or returns an unusable plan, show a basic path for the same confirmed gap and label it as such. The learner can start it immediately or retry personalization.

### 5. Resume and revise the path

The learner marks a step complete after checking its criterion. On return, they see completed steps, the next exercise and estimated time left. Completing the last step closes the path and shows what they accomplished.

When the goal or gap changes, preview which exercises will be added, removed or revised. A completed exercise still counts when its learning outcome carries over. A new outcome needs its own completion. For example, adding authentication retains credit for the working list endpoint and introduces a separate exercise for restricting access. This rule also applies when the learner retries personalization after starting a basic path.

## Acceptance walkthrough

Use a fictional CV and a small task API as the running example.

1. Import a CV mentioning Django, REST APIs and SQL. Correct one match and continue without rating every skill. A learner building an in-memory endpoint can reach their first exercise with their SQL level still unknown.
2. Select Laravel from the catalog and edit the proposed outcome. Separately, enter an already concrete project goal. It appears directly above the gap preview. Save and reopen the profile, goal and agreed outcome.
3. Use an unlisted skill as the sole target, define an outcome and complete its first exercise while review is pending. Approve the proposal or match it to an existing skill. Check for one learning target, retained completion, and no new proficiency claim. On a separate declined proposal, check the status and the learner’s ability to revise it.
4. Correct a proficiency assumption and exclude a goal-only requirement. Check that the profile reflects the first edit and the exercises respect both. For a fully covered outcome, the coverage explanation identifies the supporting experience.
5. Give the same task API outcome to two fictional learners, one who built endpoints and one who only consumed them. Check that the work in their first exercises differs, the route-builder skips introductory practice, and each learner can see the reason.
6. Complete the list endpoint and return to the next step. Add authentication to the goal, preview and apply the revision, and find the completed endpoint exercise alongside the new work.
7. Disable the LLM during goal interpretation and again during path generation. Finish defining the goal manually, complete a basic exercise, then retry personalization. Check that completed work still counts.

## First learner test

Give a developer a fictional CV matching their experience and a goal they recognize. Observe whether they can start the first exercise without coaching and explain why it was chosen for them. Record the time from CV import to starting the exercise, any questions they had to answer, and any prerequisite they feel the plan missed or repeated. Use those observations to revise the flow and the suggested exercises.

## Product choices for review

These are proposed defaults for the first release. The alternatives can be evaluated once the core journey is usable.

| Open choice | Proposed first-release behavior | Alternative or later extension |
|---|---|---|
| CV input and retention | Accept text-based PDF and offer manual entry. Keep the confirmed profile. Discard the source document and temporary extracted text after review. Personalize from confirmed profile fields. | Add DOCX and scanned-document support if learners need them. |
| Skill levels | Offer three levels learners can recognize. Can follow an example, can work independently, and can guide someone else. Allow an unknown level. | Introduce finer levels if they change the exercises learners receive. |
| Catalog review | Give one designated reviewer a queue to approve, match or decline proposals. | Add shared moderation if proposal volume warrants it. |
| Learning format | Build toward one small deliverable for project goals. Use shorter exercises tied to target skills for a role or stack. | Let learners choose between a continuous project and independent exercises. |

The first extension to consider is a daily time budget. A learner with 20 minutes could choose a shorter exercise that advances the same goal. A missed day would leave the next exercise ready when they return.
