const patterns = {
  online: /\b(online|virtual|remote|digital|webinar|video call|email|upload|submit online|website|e-learning)\b/i,
  outdoor: /\b(outdoors?|outside|jog|jogging|hike|hiking|garden|gardening|yard work|park|field|cycling|bike ride|play (?:soccer|football|basketball|tennis)|mow the lawn|wash the car)\b/i,
  indoor: /\b(indoors?|inside|at home|bedroom|classroom|library|office|laboratory|lab|study|studying|lecture notes|review notes|prepare for (?:an? )?(?:exam|quiz)|homework|cook|bake|do laundry|clean (?:my )?(?:room|bedroom))\b/i,
  campusActivity: /\b(meeting|attend|appointment|class|lecture)\b/i,
  campusPlace: /\b(at|on) (?:the )?(?:campus|university|school|office|library)\b/i,
  travel: /\b(commute|travel to|drive to|ride to|walk to|bike to|go to (?:the )?(?:campus|university|school|office|work|airport|venue)|take (?:a )?(?:bus|train|taxi)|in person|visit|on campus|at campus|at the (?:campus|university|school|office|venue)|to campus|to university|to school|to the office)\b/i,
  academic: /\b(exam|quiz|lecture|notes|study|review)\b/i,
};

export function classifyWeatherSensitivity({ title = '', description = '', category = '' } = {}) {
  const text = `${title} ${description}`.trim();
  const requires_travel = patterns.travel.test(text);
  const academicStudy = /^academic$/i.test(category) && patterns.academic.test(text);

  if (patterns.online.test(text)) return result('weather_independent', 'The task information describes work that can be completed online or digitally.', false);
  if (patterns.outdoor.test(text)) return result('outdoor', 'The task information describes an outdoor activity.', requires_travel);

  const indoor = patterns.indoor.test(text)
    || (patterns.campusActivity.test(text) && patterns.campusPlace.test(text))
    || academicStudy;

  if (indoor && requires_travel) return result('indoor', academicStudy ? 'This academic activity appears indoors and also requires travel.' : 'This appears to be an indoor activity that also requires travel.', true);
  if (requires_travel) return result('travel_dependent', 'The task information indicates travel or an in-person visit.', true);
  if (indoor) return result('indoor', academicStudy ? 'The academic task involves study or class preparation.' : 'The task information describes study or an indoor activity.', false);

  return result('unknown', 'There is not enough activity or location detail to determine weather sensitivity.', false);
}

function result(sensitivity, explanation, requires_travel) {
  return { sensitivity, source: 'deterministic', explanation, requires_travel };
}

export const weatherSensitivityLabels = {
  indoor: 'Indoor',
  outdoor: 'Outdoor',
  travel_dependent: 'Travel-dependent',
  weather_independent: 'Weather-independent',
  unknown: 'Not sure yet',
};
