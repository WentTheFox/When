/**
 * The client-side handle onto the app's fixed, curated icon palette — not
 * a free-form icon picker. app/Support/IconKey.php is the single source
 * of truth for which keys exist and their display labels; this module
 * just holds whatever it sent down as the `iconPalette` shared Inertia
 * prop (see HandleInertiaRequests::share()), seeded once at boot by
 * setIconPalette() (see app.ts). The server never accepts or sees an
 * actual icon reference for these slots — only a KEY (SettingsController
 * validates every *_icon_key with Rule::enum(IconKey::class)) — the
 * KEY -> real Lucide component mapping below is the ONE place that
 * translates our own stable names to whatever this app's installed icon
 * set currently calls them. If a future upgrade renames one of these
 * imports, this is the only line that needs to change — every *_icon_key
 * ever stored in the database keeps working unmodified. (The palette used
 * to be Font Awesome; the swap to Lucide changed nothing but this file.)
 *
 * Where Lucide has no equivalent a key is either drawn locally below in
 * Lucide's own stroke style (traffic light, checkered flag) or mapped to
 * the nearest glyph. Stored keys outlive any one icon set, so two keys can
 * share a glyph (e.g. battery-three-quarters and battery-full, since
 * Lucide's batteries have only four levels) rather than disappear.
 */
import {
  Activity,
  Anchor,
  Apple,
  ArrowDown,
  ArrowLeft,
  ArrowRight,
  ArrowUp,
  Atom,
  Baby,
  Ban,
  Battery,
  BatteryFull,
  BatteryLow,
  BatteryMedium,
  Bed,
  Bell,
  Bike,
  Book,
  Brain,
  Bug,
  Snail,
  Panda,
  Turtle,
  Rat,
  Squirrel,
  Bird,
  Rabbit,
  Disc3,
  Briefcase,
  BriefcaseBusiness,
  BriefcaseMedical,
  Building,
  Building2,
  Cake,
  CakeSlice,
  Candy,
  Calculator,
  CalendarCheck,
  CalendarHeart,
  CalendarX,
  Camera,
  Car,
  Caravan,
  Cat,
  ChartLine,
  Check,
  ChessKnight,
  ChevronDown,
  ChevronsDown,
  ChevronsUp,
  ChevronUp,
  CircleAlert,
  CircleCheck,
  CircleDot,
  CircleMinus,
  CircleX,
  Clock,
  Cloud,
  CloudMoon,
  CloudRain,
  Coffee,
  Compass,
  Computer,
  Contrast,
  createLucideIcon,
  Crown,
  CupSoda,
  Dog,
  DoorClosed,
  DoorOpen,
  Drama,
  Droplet,
  Drum,
  Dumbbell,
  Earth,
  Equal,
  Factory,
  Film,
  Fish,
  Flag,
  Flame,
  FlaskConical,
  Footprints,
  Frown,
  Gamepad,
  Gauge,
  Gem,
  Gift,
  Globe,
  Goal,
  GraduationCap,
  Guitar,
  Hammer,
  Handshake,
  IdCard,
  Heart,
  HeartPulse,
  History,
  Hourglass,
  House,
  IceCream,
  Info,
  Key,
  Landmark,
  Laptop,
  Laugh,
  Leaf,
  Library,
  Lightbulb,
  Locate,
  LocateFixed,
  Lock,
  Map,
  MapPin,
  MapPinCheck,
  MapPinHouse,
  MapPinned,
  MapPinPlus,
  Medal,
  Meh,
  Milestone,
  Minus,
  Moon,
  Mountain,
  Music,
  Navigation,
  Navigation2,
  OctagonAlert,
  OctagonX,
  Paintbrush,
  Palette,
  PartyPopper,
  PawPrint,
  PersonStanding,
  Pill,
  Pizza,
  Plane,
  Podium,
  Puzzle,
  RectangleGoggles,
  Rocket,
  Route,
  Scale,
  School,
  ScrollText,
  Send,
  Ship,
  Signature,
  Signal,
  SignalHigh,
  SignalLow,
  SignalMedium,
  SignalZero,
  Signpost,
  Smile,
  Snowflake,
  Sofa,
  Sparkles,
  Sprout,
  Star,
  StarHalf,
  Stethoscope,
  StickyNote,
  Sun,
  Tent,
  TentTree,
  Thermometer,
  ThermometerSnowflake,
  ThermometerSun,
  ThumbsDown,
  ThumbsUp,
  Ticket,
  ToggleLeft,
  ToggleRight,
  Toilet,
  Trailer,
  Train,
  TreeDeciduous,
  TreePalm,
  TrendingDown,
  TrendingUp,
  TriangleAlert,
  Trophy,
  Umbrella,
  Users,
  UsersRound,
  VenetianMask,
  Utensils,
  Volleyball,
  Volume1,
  Volume2,
  VolumeOff,
  Warehouse,
  Waypoints,
  Waves,
  Wine,
  Wrench,
  X,
  Zap,
} from '@lucide/vue';
import type { LucideIcon } from '@lucide/vue';

/** What every palette lookup returns: a Lucide icon component, rendered with PaletteIcon.vue. */
export type PaletteIcon = LucideIcon;

export interface IconOption {
  key: string;
  label: string;
  /** A single, purely cosmetic category for grouping this catalog into a browsable list (IconPicker.vue) — never a restriction on which slot this icon can be picked for. See IconKey::group()'s own doc comment. */
  group: string;
  /** Extra search terms beyond label/key — see IconKey::keywords()'s own doc comment. */
  keywords: string[];
}

export type IconSlot = 'free' | 'busy' | 'work' | 'school' | 'public' | 'sleep' | 'highlighted';

/** Lucide has no traffic light, so it is drawn here in the same 24px / 2px-stroke style. */
const trafficLight = createLucideIcon('traffic-light', [
  ['rect', { x: '7', y: '2', width: '10', height: '20', rx: '3' }],
  ['circle', { cx: '12', cy: '7', r: '1' }],
  ['circle', { cx: '12', cy: '12', r: '1' }],
  ['circle', { cx: '12', cy: '17', r: '1' }],
]);

/** Lucide has no disco ball: a hanging mirrored sphere, its facets drawn as a latitude/longitude grid. */
const discoBall = createLucideIcon('disco-ball', [
  ['path', { d: 'M12 2v4' }],
  ['circle', { cx: '12', cy: '14', r: '8' }],
  ['path', { d: 'M4 14h16' }],
  ['path', { d: 'M5.3 10h13.4' }],
  ['path', { d: 'M5.3 18h13.4' }],
  ['path', { d: 'M12 6c-3.5 4.5-3.5 11.5 0 16' }],
  ['path', { d: 'M12 6c3.5 4.5 3.5 11.5 0 16' }],
]);

/** Lucide has no fox: a head with tall pointed ears, cheeks narrowing to a pointed muzzle. */
const fox = createLucideIcon('fox', [
  ['path', { d: 'M4 3l5 4.5h6L20 3v8c0 5-5 9-8 10-3-1-8-5-8-10z' }],
  ['path', { d: 'M9 12h.01' }],
  ['path', { d: 'M15 12h.01' }],
  ['path', { d: 'M11 19h2' }],
]);

/** A longer, narrower head than the fox, with a straight muzzle. */
const wolf = createLucideIcon('wolf', [
  ['path', { d: 'M5 2l4 5h6l4-5v8c0 4-3 7-4 11H9c-1-4-4-7-4-11z' }],
  ['path', { d: 'M9 11h.01' }],
  ['path', { d: 'M15 11h.01' }],
  ['path', { d: 'M11 18h2' }],
]);

/** A round face with round ears and a small muzzle. */
const bear = createLucideIcon('bear', [
  ['circle', { cx: '6.5', cy: '6', r: '2.5' }],
  ['circle', { cx: '17.5', cy: '6', r: '2.5' }],
  ['circle', { cx: '12', cy: '13', r: '8' }],
  ['ellipse', { cx: '12', cy: '16.5', rx: '3', ry: '2' }],
  ['path', { d: 'M9 11h.01' }],
  ['path', { d: 'M15 11h.01' }],
  ['path', { d: 'M12 15.5h.01' }],
]);

/** A rounded head with pointed ears and the eye mask. */
const raccoon = createLucideIcon('raccoon', [
  ['path', { d: 'M4 4l4.5 3.5h7L20 4v8c0 5-4 8-8 8s-8-3-8-8z' }],
  ['path', { d: 'M6 11.5c2-1.5 4.5-1 5 .5-1 1.5-4 1.5-5-.5z' }],
  ['path', { d: 'M18 11.5c-2-1.5-4.5-1-5 .5 1 1.5 4 1.5 5-.5z' }],
  ['path', { d: 'M11.2 16h1.6' }],
]);

/** A narrow head with antlers. */
const deer = createLucideIcon('deer', [
  ['path', { d: 'M9 8l-3-5M6 3L3.5 4M6 3V1' }],
  ['path', { d: 'M15 8l3-5M18 3l2.5 1M18 3V1' }],
  ['path', { d: 'M9 8h6l-1 10c-.5 2-3.5 2-4 0z' }],
  ['path', { d: 'M9 8.5L5.5 10M15 8.5L18.5 10' }],
  ['path', { d: 'M10.5 12h.01' }],
  ['path', { d: 'M13.5 12h.01' }],
  ['path', { d: 'M12 18h.01' }],
]);

/** A round face with ears, cheek and forehead stripes. */
const tiger = createLucideIcon('tiger', [
  ['path', { d: 'M4.5 8.5C4 5 5 3.5 7 3.5c1.5 0 3 1 3.5 1.5h3c.5-.5 2-1.5 3.5-1.5 2 0 3 1.5 2.5 5' }],
  ['circle', { cx: '12', cy: '13.5', r: '8' }],
  ['path', { d: 'M12 6v3M10 6.5v1.5M14 6.5v1.5' }],
  ['path', { d: 'M4.5 12.5H7M5 15.5h2.5M19.5 12.5H17M19 15.5h-2.5' }],
  ['path', { d: 'M9.5 12h.01' }],
  ['path', { d: 'M14.5 12h.01' }],
  ['path', { d: 'M11 16.5h2' }],
]);

/** A face inside a scalloped mane. */
const lion = createLucideIcon('lion', [
  ['path', { d: 'M12.00 3.40A2.7 2.7 0 0 1 17.05 5.04A2.7 2.7 0 0 1 20.18 9.34A2.7 2.7 0 0 1 20.18 14.66A2.7 2.7 0 0 1 17.05 18.96A2.7 2.7 0 0 1 12.00 20.60A2.7 2.7 0 0 1 6.95 18.96A2.7 2.7 0 0 1 3.82 14.66A2.7 2.7 0 0 1 3.82 9.34A2.7 2.7 0 0 1 6.95 5.04A2.7 2.7 0 0 1 12.00 3.40z' }],
  ['circle', { cx: '12', cy: '12.5', r: '4.6' }],
  ['path', { d: 'M10.3 11.5h.01' }],
  ['path', { d: 'M13.7 11.5h.01' }],
  ['path', { d: 'M11 14.2h2' }],
]);

/** Lucide has no horse: a head in profile, ears up, a long muzzle and a few mane strokes. */
const horse = createLucideIcon('horse', [
  ['path', { d: 'M11 5.5 12 2l2 3' }],
  ['path', { d: 'M11 5.5 5.5 13C4.5 14.5 5.5 16 7 16l3-1c1 2 1.5 4 1.5 6' }],
  ['path', { d: 'M14 5c4 1 5 5 5 9v7' }],
  ['path', { d: 'M10.5 9.5h.01' }],
  ['path', { d: 'M6.3 14.2h.01' }],
  ['path', { d: 'M17 8l-2.5 1.5M18.5 11.5l-3 1M19 15l-3 .5' }],
]);

/** The horse's shorter, rounder cousin: a shorter muzzle and a tuft of forelock. */
const pony = createLucideIcon('pony', [
  ['path', { d: 'M10.5 6 11 2.5l2.5 2.5' }],
  ['path', { d: 'M10.5 6 6 12.5c-1 1.5 0 3.5 1.8 3.5l2.4-.6c.8 1.5 1.3 3 1.3 5.1' }],
  ['path', { d: 'M13.5 5C17.5 5.5 19 9 19 13.5V21' }],
  ['path', { d: 'M10 10h.01' }],
  ['path', { d: 'M7 14.3h.01' }],
  ['path', { d: 'M10.5 6c1.5.2 2.5 1.2 2.8 2.7C12 8.7 10.5 8 10.5 6z' }],
  ['path', { d: 'M16.5 8.5 14.5 10M18.5 12l-3 1' }],
]);

/** Lucide has no dragon: a horned head in profile with spikes down the neck. */
const dragon = createLucideIcon('dragon', [
  ['path', { d: 'M12.5 6.5 16 2.5l-.5 5' }],
  ['path', { d: 'M12.5 6.5C8.5 6 5.5 8.5 3.5 12.5c-.5 1.4.5 2.5 2 2.3l4.5-.8c.6 1.2 1.3 2 2.5 2.4' }],
  ['path', { d: 'M15.5 7.5c2 1.2 3.5 3.2 3.5 6 0 3-2 5.5-5.5 6.5' }],
  ['path', { d: 'M17 8.5l3-1.5-.5 3.2 2.5 1-2.5 1.5' }],
  ['path', { d: 'M9.5 10h.01' }],
  ['path', { d: 'M5.2 12.7h.01' }],
]);

/** Lucide has no shark: a fish seen from the side with a pointed snout, a tall dorsal fin, gill slits and a forked tail. */
const shark = createLucideIcon('shark', [
  ['path', { d: 'M2 15.5C6 11.5 12 10.5 16.5 12.5l5-5-1.5 6.5 2 5-5-3C12 18 6 19 2 15.5z' }],
  ['path', { d: 'M10 11.2 12.5 3.5l3.5 9' }],
  ['path', { d: 'M5.2 14.2h.01' }],
  ['path', { d: 'M8 15.2l.6 2M10 15l.6 2.2' }],
]);

/** Lucide has no otter: a round face with tiny round ears, a broad muzzle and whiskers. */
const otter = createLucideIcon('otter', [
  ['path', { d: 'M12 20.5c-4.5 0-8-3-8-7.5S7.5 5.5 12 5.5s8 3 8 7.5-3.5 7.5-8 7.5z' }],
  ['circle', { cx: '6.5', cy: '6.2', r: '1.5' }],
  ['circle', { cx: '17.5', cy: '6.2', r: '1.5' }],
  ['path', { d: 'M12 18.5c-2.2 0-4-1-4-2.6 0-1.2 1.6-2.2 4-2.2s4 1 4 2.2c0 1.6-1.8 2.6-4 2.6z' }],
  ['path', { d: 'M10.8 14.7h2.4' }],
  ['path', { d: 'M8.5 10.5h.01' }],
  ['path', { d: 'M15.5 10.5h.01' }],
  ['path', { d: 'M1.5 14.5l3 1M1.5 17.5l3-1M22.5 14.5l-3 1M22.5 17.5l-3-1' }],
]);

/** Lucide has no marten: a pointed face with large rounded ears and the pale throat bib. */
const marten = createLucideIcon('marten', [
  ['path', { d: 'M6 8.5c0-2.7 2.5-4 6-4s6 1.3 6 4c0 4-2.5 8.5-6 12-3.5-3.5-6-8-6-12z' }],
  ['path', { d: 'M6.3 7.5C4.8 5.6 5.4 3.4 7.4 3.4S10 4.8 10 5.3' }],
  ['path', { d: 'M17.7 7.5c1.5-1.9.9-4.1-1.1-4.1S14 4.8 14 5.3' }],
  ['path', { d: 'M9.5 10h.01' }],
  ['path', { d: 'M14.5 10h.01' }],
  ['path', { d: 'M11.2 16.2h1.6' }],
  ['path', { d: 'M9.8 17.5 12 20.2l2.2-2.7' }],
]);

/** Lucide has no ferret: a slim face with small ears and a bandit mask. */
const ferret = createLucideIcon('ferret', [
  ['path', { d: 'M6.5 6.5C6 5 7.5 3.8 9 4.8L10.5 6h3L15 4.8c1.5-1 3 .2 2.5 1.7.5 6 .5 10-5.5 14.5C6 16.5 6 12.5 6.5 6.5z' }],
  ['path', { d: 'M7.5 11c2-1.2 3.5-.8 4 .5-.8 1.5-3.5 1.5-4-.5z' }],
  ['path', { d: 'M16.5 11c-2-1.2-3.5-.8-4 .5.8 1.5 3.5 1.5 4-.5z' }],
  ['path', { d: 'M11.2 16.8h1.6' }],
]);

/** Lucide has no checkered flag: a pole, a four-by-two board and its filled squares. */
const flagCheckered = createLucideIcon('flag-checkered', [
  ['path', { d: 'M4 22V2' }],
  ['rect', { x: '4', y: '2', width: '16', height: '10' }],
  ['rect', { x: '4', y: '2', width: '4', height: '5', fill: 'currentColor', stroke: 'none' }],
  ['rect', { x: '12', y: '2', width: '4', height: '5', fill: 'currentColor', stroke: 'none' }],
  ['rect', { x: '8', y: '7', width: '4', height: '5', fill: 'currentColor', stroke: 'none' }],
  ['rect', { x: '16', y: '7', width: '4', height: '5', fill: 'currentColor', stroke: 'none' }],
]);

/** This app's own key -> the actual icon it currently renders as. Keep in sync with App\Support\IconKey's cases (same key set, one entry each) — icon-palette.test.ts enforces it. */
const ICON_KEY_TO_LUCIDE: Record<string, PaletteIcon> = {
  moon: Moon,
  bed: Bed,
  'cloud-moon': CloudMoon,
  briefcase: Briefcase,
  laptop: Laptop,
  building: Building,
  'chart-line': ChartLine,
  check: Check,
  'calendar-check': CalendarCheck,
  sun: Sun,
  coffee: Coffee,
  star: Star,
  heart: Heart,
  users: Users,
  gift: Gift,
  bell: Bell,
  ban: Ban,
  lock: Lock,
  x: X,
  alert: TriangleAlert,
  'calendar-x': CalendarX,
  clock: Clock,
  house: House,
  plane: Plane,
  dumbbell: Dumbbell,
  book: Book,
  utensils: Utensils,
  gamepad: Gamepad,
  music: Music,
  'music-disc': Disc3,
  'disco-ball': discoBall,
  car: Car,
  paw: PawPrint,
  'thumbs-up': ThumbsUp,
  flag: Flag,
  city: Building2,
  industry: Factory,
  warehouse: Warehouse,
  'building-columns': Landmark,
  'user-tie': BriefcaseBusiness,
  handshake: Handshake,
  signature: Signature,
  'id-card': IdCard,
  'venetian-mask': VenetianMask,
  'people-group': UsersRound,
  'door-open': DoorOpen,
  'door-closed': DoorClosed,
  'toggle-on': ToggleRight,
  'toggle-off': ToggleLeft,
  signal: Signal,
  'circle-check': CircleCheck,
  'circle-xmark': CircleX,
  poop: Toilet,
  'battery-full': BatteryFull,
  'battery-three-quarters': BatteryFull,
  'battery-half': BatteryMedium,
  'battery-quarter': BatteryLow,
  'battery-empty': Battery,
  caravan: Caravan,
  trailer: Trailer,
  tent: Tent,
  campground: TentTree,
  tree: TreeDeciduous,
  books: Library,
  apple: Apple,
  school: School,
  brain: Brain,
  math: Calculator,
  chemistry: FlaskConical,
  science: Atom,
  history: History,
  geography: Earth,
  computer: Computer,
  graduate: ScrollText,
  'graduation-cap': GraduationCap,
  mountain: Mountain,
  leaf: Leaf,
  seedling: Sprout,
  compass: Compass,
  'umbrella-beach': TreePalm,
  'person-hiking': Footprints,
  fire: Flame,
  cloud: Cloud,
  'cloud-rain': CloudRain,
  snowflake: Snowflake,
  bolt: Zap,
  umbrella: Umbrella,
  droplet: Droplet,
  cat: Cat,
  dog: Dog,
  fish: Fish,
  fox,
  wolf,
  bear,
  raccoon,
  deer,
  tiger,
  lion,
  rabbit: Rabbit,
  bird: Bird,
  squirrel: Squirrel,
  rat: Rat,
  turtle: Turtle,
  panda: Panda,
  snail: Snail,
  bug: Bug,
  horse,
  pony,
  dragon,
  shark,
  otter,
  marten,
  ferret,
  'pizza-slice': Pizza,
  'mug-saucer': CupSoda,
  'ice-cream': IceCream,
  'cake-candles': Cake,
  'cake-slice': CakeSlice,
  candy: Candy,
  wine: Wine,
  'party-popper': PartyPopper,
  sparkles: Sparkles,
  'calendar-heart': CalendarHeart,
  futbol: Goal,
  basketball: CircleDot,
  bicycle: Bike,
  'person-running': Activity,
  'person-swimming': Waves,
  volleyball: Volleyball,
  train: Train,
  ship: Ship,
  rocket: Rocket,
  'paper-plane': Send,
  map: Map,
  globe: Globe,
  anchor: Anchor,
  'map-pin': MapPin,
  'map-pinned': MapPinned,
  'map-pin-plus': MapPinPlus,
  'map-pin-check': MapPinCheck,
  'map-pin-house': MapPinHouse,
  navigation: Navigation,
  'navigation-arrow': Navigation2,
  locate: Locate,
  'locate-fixed': LocateFixed,
  route: Route,
  signpost: Signpost,
  milestone: Milestone,
  waypoints: Waypoints,
  'heart-pulse': HeartPulse,
  pills: Pill,
  stethoscope: Stethoscope,
  'briefcase-medical': BriefcaseMedical,
  wrench: Wrench,
  hammer: Hammer,
  key: Key,
  couch: Sofa,
  'scale-balanced': Scale,
  palette: Palette,
  paintbrush: Paintbrush,
  camera: Camera,
  film: Film,
  guitar: Guitar,
  drum: Drum,
  'puzzle-piece': Puzzle,
  ticket: Ticket,
  'masks-theater': Drama,
  'chess-knight': ChessKnight,
  'vr-cardboard': RectangleGoggles,
  baby: Baby,
  child: PersonStanding,
  crown: Crown,
  ring: Gem,
  lightbulb: Lightbulb,
  'signal-0': SignalZero,
  'signal-1': SignalLow,
  'signal-2': SignalMedium,
  'signal-3': SignalHigh,
  thermometer: Thermometer,
  'thermometer-snowflake': ThermometerSnowflake,
  'thermometer-sun': ThermometerSun,
  gauge: Gauge,
  hourglass: Hourglass,
  'volume-off': VolumeOff,
  'volume-low': Volume1,
  'volume-high': Volume2,
  'face-frown': Frown,
  'face-meh': Meh,
  'face-smile': Smile,
  'face-grin-beam': Laugh,
  'star-half': StarHalf,
  'circle-dot': CircleDot,
  'circle-half-stroke': Contrast,
  medal: Medal,
  trophy: Trophy,
  'ranking-star': Podium,
  'thumbs-down': ThumbsDown,
  equals: Equal,
  minus: Minus,
  'arrow-up': ArrowUp,
  'arrow-down': ArrowDown,
  'arrow-left': ArrowLeft,
  'arrow-right': ArrowRight,
  'angle-up': ChevronUp,
  'angle-down': ChevronDown,
  'angles-up': ChevronsUp,
  'angles-down': ChevronsDown,
  'arrow-trend-up': TrendingUp,
  'arrow-trend-down': TrendingDown,
  'traffic-light': trafficLight,
  'flag-checkered': flagCheckered,
  'no-entry': CircleMinus,
  info: Info,
  'circle-exclamation': CircleAlert,
  'octagon-exclamation': OctagonAlert,
  stop: OctagonX,
  'sticky-note': StickyNote,
};

let icons: IconOption[] = [];
let defaultKeys: Record<IconSlot, string> = {
  free: '',
  busy: '',
  work: '',
  school: '',
  public: '',
  sleep: '',
  highlighted: '',
};

/** Called once at boot (app.ts) with the `iconPalette` shared prop from the initial page load. */
export function setIconPalette(list: IconOption[], defaults: Record<IconSlot, string>): void {
  icons = list;
  defaultKeys = defaults;
}

export function getIconPalette(): IconOption[] {
  return icons;
}

export function getDefaultIconKey(slot: IconSlot): string {
  return defaultKeys[slot];
}

/** Resolves a (possibly unset/invalid) stored key to an actual icon for the given slot, falling back to that slot's default. */
export function resolveIcon(key: string | null | undefined, slot: IconSlot): PaletteIcon {
  const resolvedKey = (key && ICON_KEY_TO_LUCIDE[key]) ? key : defaultKeys[slot];

  return ICON_KEY_TO_LUCIDE[resolvedKey] ?? Check;
}

export function paletteIconFor(key: string): PaletteIcon | undefined {
  return ICON_KEY_TO_LUCIDE[key];
}
