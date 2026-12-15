# Checking pinned tickets against the real uniCenta classes

`SharedTicketEncoder` writes a Java object stream by hand. These two programs
prove the real uniCenta oPOS 3.91.3 classes read it. Dev PC only; nothing here
runs in the app or its tests.

- `Dump.java`: reads a blob and prints the ticket as the till would see it.
- `Ref.java`: writes the sample ticket of `SharedTicketEncoderTest` from Java.

On the dev PC, in `~/unicenta-lab` (a Java 8 JDK is in `jdk8/`):

```bash
cd ~/unicenta-lab
S=src/3.91.3/src/main/java
CP=$(ls app/5.0/lib/*.jar | tr '\n' ':')      # third-party libraries only

# The real ticket classes, from the 3.91.3 source
jdk8/bin/javac -nowarn -Xprefer:source -encoding UTF-8 -proc:none -sourcepath $S -cp "$CP" -d build391 \
  $S/com/openbravo/pos/ticket/{TicketInfo,TicketLineInfo,TaxInfo}.java

# The harness
jdk8/bin/javac -nowarn -cp build391 -d harness391 /var/www/html/osmanagercl/tests/Fixtures/till-pins/harness/*.java

# Read a ticket
jdk8/bin/java -cp build391:harness391 Dump /var/www/html/osmanagercl/tests/Fixtures/till-pins/sample-ticket.bin
```

The output should match `../sample-ticket.dump.txt`. To check a ticket that was
really pushed, save `SHAREDTICKETS.CONTENT` to a file and `Dump` that.

`-Xprefer:source` matters: a library jar on the classpath carries an old
`ProductInfoExt` that otherwise wins over the source.
