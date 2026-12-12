module.exports = {
  apps: [
    {
      name: 'codesync-relay',
      script: 'server.js',
      cwd: __dirname + '/../realtime-relay',
      instances: 1,
      exec_mode: 'fork',
      autorestart: true,
      max_memory_restart: '256M',
      env: {
        NODE_ENV: 'production',
        RELAY_HOST: '127.0.0.1',
        RELAY_PORT: 8765,
        ROOM_IDLE_TTL_MS: 1800000,
      },
    },
  ],
};
