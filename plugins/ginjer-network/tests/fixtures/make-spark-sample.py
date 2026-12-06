"""
Builds spark-sample.sparkprofile with Google's protobuf library from spark's real .proto files, so
the PHP reader is checked against the actual schema (field numbers, nesting, packed fields) and not
just against an encoder written by the same hand.

    pip install grpcio-tools
    curl -O https://raw.githubusercontent.com/lucko/spark/master/spark-common/src/main/proto/spark/spark.proto
    curl -O https://raw.githubusercontent.com/lucko/spark/master/spark-common/src/main/proto/spark/spark_sampler.proto
    # put both under protos/spark/, then:
    python -m grpc_tools.protoc -Iprotos --python_out=gen protos/spark/spark.proto protos/spark/spark_sampler.proto
    PYTHONPATH=gen python make-spark-sample.py spark-sample.sparkprofile

The profile is a made-up Paper server thread (two time windows, 24 ticks):

  n0  MinecraftServer.runServer                      400  (200 + 200)
  n1   MinecraftServer.tickServer                    400
  n2    ServerLevel.tick                             200
  n3     SimplePluginManager.callEvent                80
  n4      com.example.shop.ShopListener.onBreak       70   plugin ChestShop
  n9       com.example.shop.db.Query.run              50   plugin ChestShop
  n10       java.sql.PreparedStatement.executeQuery   30   (the JDK, called by ChestShop)
  n5    CraftScheduler.mainThreadHeartbeat           120
  n6     me.dyn.Renderer.run                          48   plugin Dynmap
  n7     com.example.shop.Cleanup.run                 16   plugin ChestShop
  n8    Mob.tick                                      60

Expected: ChestShop 86 ms (20 + 20 + 30 + 16), Dynmap 48 ms, of 400 ms on the server thread.
A second thread ("Async Chat Thread") must be ignored.
"""
import sys

from spark import spark_pb2, spark_sampler_pb2 as s

data = s.SamplerData()
m = data.metadata
m.start_time = 1_700_000_000_000
m.end_time = 1_700_000_060_000
m.interval = 4000
m.number_of_ticks = 24
m.platform_metadata.name = "Paper"
m.platform_metadata.version = "1.21.11-git"
m.platform_metadata.minecraft_version = "1.21.11"
m.platform_statistics.tps.last1m = 19.6
m.platform_statistics.tps.last5m = 19.9
m.platform_statistics.tps.last15m = 20.0
m.platform_statistics.mspt.last1m.mean = 41.5
m.platform_statistics.mspt.last1m.max = 88.0
m.platform_statistics.player_count = 37
m.platform_statistics.world.total_entities = 9120
data.time_windows.extend([1, 2])

nodes = [
    # index: (class, method, [window1, window2], children)
    (0, "net.minecraft.server.MinecraftServer", "runServer", [200, 200], [1]),
    (1, "net.minecraft.server.MinecraftServer", "tickServer", [200, 200], [2, 5, 8]),
    (2, "net.minecraft.server.level.ServerLevel", "tick", [100, 100], [3]),
    (3, "org.bukkit.plugin.SimplePluginManager", "callEvent", [40, 40], [4]),
    (4, "com.example.shop.ShopListener", "onBreak", [35, 35], [9]),
    (5, "org.bukkit.craftbukkit.scheduler.CraftScheduler", "mainThreadHeartbeat", [60, 60], [6, 7]),
    (6, "me.dyn.Renderer", "run", [24, 24], []),
    (7, "com.example.shop.Cleanup", "run", [8, 8], []),
    (8, "net.minecraft.world.entity.Mob", "tick", [30, 30], []),
    (9, "com.example.shop.db.Query", "run", [25, 25], [10]),
    (10, "java.sql.PreparedStatement", "executeQuery", [15, 15], []),
]

server = data.threads.add()
server.name = "Server thread"
server.times.extend([200.0, 200.0])
for _, cls, method, times, children in nodes:
    n = server.children.add()
    n.class_name = cls
    n.method_name = method
    n.times.extend([float(t) for t in times])
    n.children_refs.extend(children)
server.children_refs.append(0)

chat = data.threads.add()
chat.name = "Async Chat Thread #1"
chat.times.extend([500.0, 500.0])  # busier than the server thread: it must still not count
c = chat.children.add()
c.class_name = "com.example.chat.Formatter"
c.method_name = "format"
c.times.extend([500.0, 500.0])
chat.children_refs.append(0)

data.class_sources["com.example.shop.ShopListener"] = "ChestShop"
data.class_sources["com.example.shop.db.Query"] = "ChestShop"
data.class_sources["com.example.shop.Cleanup"] = "ChestShop"
data.class_sources["me.dyn.Renderer"] = "Dynmap"
data.class_sources["com.example.chat.Formatter"] = "ChatPlus"

with open(sys.argv[1], "wb") as f:
    f.write(data.SerializeToString())
