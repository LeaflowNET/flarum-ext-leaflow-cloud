const config = require('flarum-webpack-config')();
module.exports = (_, argv) => ({ ...config, devtool: argv.mode === 'production' ? false : config.devtool });
