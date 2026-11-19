export type Mentor = {
  id: string;
  name: string;
  initials: string;
  color: string;
  profession: string;
  field: string; // Major / field of study
  university: string;
  degree: string;
  rating: number;
  reviews: number;
  chatPrice: number; // per question
  zoomPrice: number; // per 30 min
  tags: string[];
  bio: string;
  experience: string;
  languages: string[];
  availableWeekdays: number[];
  slots: string[];
  /** IANA zone the mentor's slot times are expressed in (API mentors only). */
  timezone?: string;
};
