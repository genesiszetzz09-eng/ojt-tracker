const { MongoClient, ServerApiVersion } = require('mongodb');

const uri = 'mongodb://gokuwukong23_db_user:gokuwukong23_db_user@ac-maic4wf-shard-00-00.yfhhmtf.mongodb.net:27017,ac-maic4wf-shard-00-01.yfhhmtf.mongodb.net:27017,ac-maic4wf-shard-00-02.yfhhmtf.mongodb.net:27017/?tls=true&replicaSet=atlas-lnsqqw-shard-0&authSource=admin&appName=Cluster0';

const client = new MongoClient(uri, {
  serverApi: {
    version: ServerApiVersion.v1,
    strict: true,
    deprecationErrors: true,
  }
});

async function run() {
  try {
    await client.connect();
    await client.db('admin').command({ ping: 1 });
    console.log('CONNECTED');
  } catch (err) {
    console.error('FAILED');
    console.error(err.message);
  } finally {
    await client.close();
  }
}

run();
