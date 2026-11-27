/** Upper limits the server enforces, repeated here so a form can say so before it sends anything. */

/** The highest price for a dish, size, add-on or deal, in PKR. */
export const MAX_PRICE_PKR = 10_000_000;

export const MAX_PRICE_MESSAGE = 'The price cannot be more than PKR 10,000,000.';

/** Longest business or contact phone text the server accepts. */
export const MAX_PHONE_LENGTH = 30;
