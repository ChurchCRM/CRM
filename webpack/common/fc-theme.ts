import breezyTheme from "fullcalendar/themes/breezy";
import classicTheme from "fullcalendar/themes/classic";
import formaTheme from "fullcalendar/themes/forma";
import monarchTheme from "fullcalendar/themes/monarch";
import pulseTheme from "fullcalendar/themes/pulse";

const FC_THEMES = {
  forma: formaTheme,
  classic: classicTheme,
  breezy: breezyTheme,
  monarch: monarchTheme,
  pulse: pulseTheme,
};

export function resolveFcTheme(name?: string | null) {
  return (name && FC_THEMES[name as keyof typeof FC_THEMES]) || formaTheme;
}
