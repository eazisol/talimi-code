/**
 * Batch 9 / G5 planner + assistant preference strings.
 * AR/HE mirror English until a native review (per project dictionary rule).
 */
const en = {
  planner: {
    pageTitle: "Planner",
    title: "Study planner",
    body: "Assignments, goals and reminders the Talimi Assistant can use as private context.",
    loadFailed: "Could not load your planner.",
    tabAssignments: "Assignments",
    tabGoals: "Goals",
    tabReminders: "Reminders",
    tabPreferences: "Preferences",
    emptyAssignments: "No assignments yet.",
    emptyGoals: "No goals yet.",
    emptyReminders: "No reminders yet.",
    addAssignment: "Add assignment",
    addGoal: "Add goal",
    addReminder: "Add reminder",
    edit: "Edit",
    delete: "Delete",
    save: "Save",
    cancel: "Cancel",
    titleLabel: "Title",
    dueAtLabel: "Due",
    statusLabel: "Status",
    notesLabel: "Notes",
    courseLabel: "Course (optional)",
    noCourse: "No course",
    targetLabel: "Target",
    progressLabel: "Progress",
    periodLabel: "Period",
    remindAtLabel: "Remind at",
    statusPending: "Pending",
    statusInProgress: "In progress",
    statusDone: "Done",
    statusCancelled: "Cancelled",
    periodDaily: "Daily",
    periodWeekly: "Weekly",
    periodMonthly: "Monthly",
    periodSemester: "Semester",
    periodCustom: "Custom",
    sent: "Sent",
    pending: "Pending",
    saved: "Saved.",
    deleted: "Deleted.",
    saveFailed: "Could not save.",
    deleteFailed: "Could not delete.",
    deleteConfirm: "Delete this item?",
    remindersToggle: "In-app reminders",
    remindersToggleHelp:
      "When off, your reminders stay saved but no notification is delivered. Turn it back on to receive them.",
    personalContext: "Personal context",
    personalContextHelp:
      "When on, the assistant may use your upcoming assignments, goals, calendar events and sessions in its private prompt. This is never sent to providers.",
    wellbeing: "Wellbeing tips",
    wellbeingHelp:
      "Soft study-balance tips only. Off by default. Requires your consent and a platform flag. The assistant will never diagnose mental health.",
    wellbeingPlatformOff: "Wellbeing tips are disabled on this environment.",
    consentEnable: "I consent to soft study-balance tips",
    consentRevoke: "Revoke wellbeing consent",
    consentedAt: "Consented {at}",
    notConsented: "Not consented",
    browseProviders: "Browse providers",
    viewProviderToBook: "Open provider profile to book",
    suggestionNote: "Opens the providers list. Booking always needs your explicit action.",
  },
};

const ar: typeof en = {
  planner: { ...en.planner },
};

const he: typeof en = {
  planner: { ...en.planner },
};

export const assistantG5Sections = { en, ar, he };
