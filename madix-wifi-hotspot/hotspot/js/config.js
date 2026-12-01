/*
 * Madix WiFi — page settings (edit freely; plain JavaScript)
 */
var MADIX_CONFIG = {
  // after a successful login: 'status' = the connection status page, 'original' = the page the user asked for
  afterLogin: 'status',
  // seconds before the automatic redirect on the success and logout pages
  aloginSeconds: 3,
  logoutSeconds: 5,
  // how often the status page refreshes its numbers in the background (seconds)
  statusRefresh: 30,
  // how many cards "Saved cards" keeps (the newest ones)
  savedCardsMax: 3
};
