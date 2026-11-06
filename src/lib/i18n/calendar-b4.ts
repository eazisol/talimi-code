/**
 * Calendar strings added in batch 4 (Arabic and Hebrew need a native review).
 */
const en = {
  calendarB4: {
    today: "Today",
    connectedAs: "Google account: {email}",
  },
};

const ar: typeof en = {
  calendarB4: {
    today: "اليوم",
    connectedAs: "حساب Google: {email}",
  },
};

const he: typeof en = {
  calendarB4: {
    today: "היום",
    connectedAs: "חשבון Google: {email}",
  },
};

export const calendarB4Sections = { en, ar, he };
