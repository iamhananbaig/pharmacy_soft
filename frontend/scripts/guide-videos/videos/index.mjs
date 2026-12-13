import sale from './sale.mjs';
import ret from './return.mjs';
import closing from './closing.mjs';
import receiving from './receiving.mjs';
import dayend from './dayend.mjs';

/** In the order they are recorded (later ones use the bills the earlier ones made). */
export const VIDEOS = [sale, ret, closing, receiving, dayend];
